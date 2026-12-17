/**
 * Drops the earlier of each repeated key in a YAML block mapping.
 *
 * This is the delivery-time form of the PHP `LegacyYamlRewriter`. The 2013 YAML parser kept the
 * last
 * value of a repeated key, and Symfony YAML throws "Duplicate key". The rewrite works on lines, so
 * every line it keeps stays byte for byte. A repeat it cannot judge stays and goes to the refusal
 * list: a repeat inside a flow mapping, or any repeat in a document with tab indentation. The PHP
 * class is the reference; `tests/ts/yaml-duplicates.test.ts` holds this port to its output.
 *
 * @module
 */

/** one repeat that was left as written, with the line it is on and why */
export type YamlDuplicateRefused = { line: number; reason: string };

/** the rewritten source and the repeats that stayed */
export type YamlDuplicateResult = { code: string; refused: YamlDuplicateRefused[] };

type Mapping = { col: number; keys: Map<string, number> };
type Repeat = { earlier: number; key: string; col: number };

const KEY =
	/^('(?:[^']|'')*'|"(?:[^"\\]|\\.)*"|[^ \t#'"\[\]{},&*!|>%@`\-][^#]*?)[ \t]*:(?=[ \t]|$)/;
const BLOCK = /^[|>][0-9+\-]*([ \t]+#.*)?$/;
const MARKER = /^---([ \t]|$)/;
const TABBED = /^[ \t]*\t/;

const body = (line: string): string => line.replace(/[\r\n]+$/, '');
const trimSpace = (text: string): string => text.replace(/^[ \t]+|[ \t]+$/g, '');
const trimLayout = (text: string): string => text.replace(/^[ \t\r\n]+|[ \t\r\n]+$/g, '');
const rtrimSpace = (text: string): string => text.replace(/[ \t]+$/, '');

/** the count of characters from `at` that are all in `chars` (strspn) */
function span(text: string, at: number, chars: string): number {
	let n = 0;
	while (at + n < text.length && chars.includes(text.charAt(at + n))) n++;
	return n;
}

function isItem(rest: string): boolean {
	return rest === '-' || rest.startsWith('- ') || rest.startsWith('-\t');
}

function normalizeKey(raw: string): string {
	if (raw.length >= 2 && raw.startsWith("'") && raw.endsWith("'")) {
		return raw.slice(1, -1).replace(/''/g, "'");
	}
	if (raw.length >= 2 && raw.startsWith('"') && raw.endsWith('"')) return raw.slice(1, -1);
	return raw;
}

function opensQuote(text: string, k: number): boolean {
	return k === 0 || '{[,: \t\r\n'.includes(text.charAt(k - 1));
}

function isBlankOrComment(text: string): boolean {
	const trimmed = trimSpace(text);
	return trimmed === '' || trimmed.charAt(0) === '#';
}

function pop(stack: Mapping[], col: number): void {
	let top = stack[stack.length - 1];
	while (top !== undefined && top.col > col) {
		stack.pop();
		top = stack[stack.length - 1];
	}
}

function register(
	stack: Mapping[],
	repeats: Repeat[],
	key: string,
	line: number,
	col: number
): void {
	pop(stack, col);
	const top = stack[stack.length - 1];
	if (top !== undefined && top.col === col) {
		const earlier = top.keys.get(key);
		if (earlier !== undefined) repeats.push({ earlier, key, col });
		top.keys.set(key, line);
	} else {
		stack.push({ col, keys: new Map([[key, line]]) });
	}
}

// blank and comment lines count only when a nested line follows them
function blockEnd(lines: string[], from: number, to: number, col: number): number {
	let end = from;
	for (let k = from + 1; k < to; k++) {
		const text = body(lines[k] ?? '');
		const trimmed = trimSpace(text);
		if (trimmed === '') continue;
		const indent = span(text, 0, ' ');
		if (indent > col || (indent === col && isItem(text.slice(indent)))) {
			end = k;
		} else if (trimmed.charAt(0) !== '#') {
			break;
		}
	}
	return end;
}

/** the first line after a block scalar that starts on `from` and is indented past `col` */
function skipScalar(lines: string[], from: number, to: number, col: number): number {
	let j = from;
	while (j < to) {
		const text = body(lines[j] ?? '');
		if (trimSpace(text) !== '' && span(text, 0, ' ') <= col) break;
		j++;
	}
	return j;
}

/** the offset of the bracket that closes the one at `open`, or null */
function closer(text: string, open: number): number | null {
	let depth = 0;
	let quote = '';
	for (let k = open; k < text.length; k++) {
		const c = text.charAt(k);
		if (quote === "'") {
			if (c === "'") quote = '';
		} else if (quote === '"') {
			if (c === '\\') k++;
			else if (c === '"') quote = '';
		} else if ((c === "'" || c === '"') && opensQuote(text, k)) {
			quote = c;
		} else if (c === '{' || c === '[') {
			depth++;
		} else if (c === '}' || c === ']') {
			if (--depth === 0) return k;
		}
	}
	return null;
}

/** the offsets of `char` in [from, to) that sit outside quotes and nested brackets */
function topLevel(text: string, from: number, to: number, char: string): number[] {
	const at: number[] = [];
	let depth = 0;
	let quote = '';
	for (let k = from; k < to; k++) {
		const c = text.charAt(k);
		if (quote === "'") {
			if (c === "'") quote = '';
		} else if (quote === '"') {
			if (c === '\\') k++;
			else if (c === '"') quote = '';
		} else if ((c === "'" || c === '"') && opensQuote(text, k)) {
			quote = c;
		} else if (depth === 0 && c === char) {
			at.push(k);
		} else if (c === '{' || c === '[') {
			depth++;
		} else if (c === '}' || c === ']') {
			depth--;
		}
	}
	return at;
}

/** collects the repeated keys of the flow at `open` and of the flows nested in its values */
function flowRepeats(text: string, open: number, repeats: [number, string][]): void {
	const close = closer(text, open);
	if (close === null) return;
	const ends = [...topLevel(text, open + 1, close, ','), close];
	const seen = new Set<string>();
	let from = open + 1;
	for (const end of ends) {
		const colon = topLevel(text, from, end, ':')[0] ?? null;
		const keyEnd = colon ?? end;
		const key = normalizeKey(trimLayout(text.slice(from, keyEnd)));
		if (key !== '') {
			if (seen.has(key)) repeats.push([from + span(text, from, ' \t\r\n'), key]);
			seen.add(key);
		}
		if (colon !== null) {
			const value = colon + 1 + span(text, colon + 1, ' \t\r\n');
			if (value < end && text.charAt(value) === '{') flowRepeats(text, value, repeats);
		}
		from = end + 1;
	}
}

/** checks the flow mapping opening at `at` on line `from`; returns the first line after it */
function flow(
	lines: string[],
	from: number,
	to: number,
	at: number,
	found: YamlDuplicateRefused[]
): number {
	let chunk = '';
	let j = from;
	while (j < to && closer(chunk, 0) === null) {
		chunk += j === from ? (lines[j] ?? '').slice(at) : (lines[j] ?? '');
		j++;
	}
	if (closer(chunk, 0) === null) {
		found.push({ line: from + 1, reason: 'a flow mapping that is not closed' });
		return from + 1;
	}
	const repeats: [number, string][] = [];
	flowRepeats(chunk, 0, repeats);
	for (const [offset, key] of repeats) {
		const newlines = chunk.slice(0, offset).split('\n').length - 1;
		found.push({
			line: from + 1 + newlines,
			reason: `duplicate key "${key}" in a flow mapping`
		});
	}
	return j;
}

function scanDocument(
	lines: string[],
	from: number,
	to: number,
	removed: Set<number>,
	found: YamlDuplicateRefused[]
): void {
	let tabbed = false;
	const stack: Mapping[] = [];
	const repeats: Repeat[] = [];
	let i = from;
	while (i < to) {
		const text = body(lines[i] ?? '');
		if (isBlankOrComment(text)) {
			i++;
			continue;
		}
		if (TABBED.test(text)) tabbed = true;
		const indent = span(text, 0, ' ');
		pop(stack, indent);
		let col = indent;
		while (isItem(text.slice(col))) {
			col++;
			col += span(text, col, ' \t');
		}
		let at = col;
		let keyCol = indent;
		const match = KEY.exec(text.slice(col));
		if (match !== null) {
			register(stack, repeats, normalizeKey(match[1] ?? ''), i, col);
			keyCol = col;
			at = col + match[0].length;
			at += span(text, at, ' \t');
		}
		const value = rtrimSpace(text.slice(at));
		if (value.startsWith('{')) {
			i = flow(lines, i, to, at, found);
		} else if (BLOCK.test(value)) {
			i = skipScalar(lines, i + 1, to, keyCol);
		} else {
			i++;
		}
	}
	for (const { earlier, key, col } of repeats) {
		if (tabbed) {
			found.push({
				line: earlier + 1,
				reason: `duplicate key "${key}" in a document with tab indentation`
			});
			continue;
		}
		const first = body(lines[earlier] ?? '');
		if (isItem(first.slice(span(first, 0, ' ')))) {
			found.push({
				line: earlier + 1,
				reason: `duplicate key "${key}" opens a sequence item`
			});
			continue;
		}
		const end = blockEnd(lines, earlier, to, col);
		for (let k = earlier; k <= end; k++) removed.add(k);
	}
}

/**
 * Removes each earlier occurrence of a repeated key in a YAML source.
 *
 * The answer holds the rewritten source, which is the input string itself when nothing is removed,
 * and a `refused` row for each repeat left as written, in line order.
 */
export function dedupeYamlKeys(source: string): YamlDuplicateResult {
	const lines = source.split(/(?<=\n)/).filter((line) => line !== '');
	const removed = new Set<number>();
	const found: YamlDuplicateRefused[] = [];
	let from = 0;
	for (let i = 1; i < lines.length; i++) {
		if (MARKER.test(body(lines[i] ?? ''))) {
			scanDocument(lines, from, i, removed, found);
			from = i;
		}
	}
	scanDocument(lines, from, lines.length, removed, found);
	found.sort((a, b) => a.line - b.line);
	if (removed.size === 0) return { code: source, refused: found };
	return {
		code: lines.filter((_, i) => !removed.has(i)).join(''),
		refused: found
	};
}

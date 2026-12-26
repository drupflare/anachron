/**
 * Gives a Drupal 7 three-argument `->addIndex()` call the `$spec` that Drupal 11 requires.
 *
 * This is the delivery-time form of the PHP `LegacyAddIndexRewriter`. A call with a comment, a
 * named or spread argument, or a function call in its table or fields is left as written. The
 * rewrite inserts `db_index_spec(table, fields)` before the closing parenthesis; a call that already
 * has four arguments is not matched, so a second run changes nothing. A `->tablePrefix()` call
 * becomes `->getPrefix()`.
 * `tests/ts/legacy-add-index.test.ts` holds this port to the PHP class byte for byte.
 *
 * @module
 */
import { type PhpToken, tokenize } from './php-tokens.js';

/** the first and last token index of an argument, both non-whitespace */
type Range = [number, number];

/** the argument ranges of one call and the index of its closing parenthesis */
type Call = { args: Range[]; close: number };

/** rewrites every three-argument `->addIndex()` call of a PHP source */
export function rewriteAddIndex(source: string): string {
	const tokens = tokenize(source);
	const insert = new Map<number, string>();
	const renamed = new Map<number, string>();
	tokens.forEach((token, index) => {
		const match = matchCall(tokens, index);
		if (match !== undefined) {
			insert.set(match.close, `, db_index_spec(${match.table}, ${match.fields})`);
		}
		if (token.s !== '->') return;
		const name = nextSignificant(tokens, index);
		if (name >= 0 && tokens[name]?.s === 'tablePrefix') renamed.set(name, 'getPrefix');
		if (name >= 0 && tokens[name]?.s === 'key' && followsMerge(tokens, index, name)) {
			renamed.set(name, 'keys');
		}
	});
	if (insert.size === 0 && renamed.size === 0) return source;
	return tokens
		.map((token, index) => (insert.get(index) ?? '') + (renamed.get(index) ?? token.s))
		.join('');
}

/** a one-argument `->key()` chained straight on `->merge()`, which Drupal 11 takes as keys() */
function followsMerge(tokens: PhpToken[], arrow: number, name: number): boolean {
	const open = nextSignificant(tokens, name);
	if (open < 0 || tokens[open]?.s !== '(') return false;
	const call = argumentsOf(tokens, open);
	if (call === undefined || call.args.length !== 1) return false;
	let depth = 0;
	let seen = false;
	for (let index = arrow - 1; index >= 0; index--) {
		const token = tokens[index];
		if (token === undefined || token.t === 'T_WHITESPACE') continue;
		if (token.s === ')') {
			depth++;
			seen = true;
		} else if (token.s === '(') {
			depth--;
			if (depth === 0) {
				const before = previousSignificant(tokens, index);
				return asciiLower(tokens[before]?.s ?? '') === 'merge';
			}
		} else if (!seen) {
			return false;
		}
	}
	return false;
}

/** matches `->addIndex(table, name, fields)` starting at an arrow token */
function matchCall(
	tokens: PhpToken[],
	index: number
): { table: string; fields: string; close: number } | undefined {
	if (tokens[index]?.s !== '->') return undefined;
	const name = nextSignificant(tokens, index);
	if (name < 0 || tokens[name]?.t !== 'T_STRING') return undefined;
	if (asciiLower(tokens[name]?.s ?? '') !== 'addindex') return undefined;
	const open = nextSignificant(tokens, name);
	if (open < 0 || tokens[open]?.s !== '(') return undefined;
	const call = argumentsOf(tokens, open);
	if (call === undefined || call.args.length !== 3) return undefined;
	const [table, , fields] = call.args as [Range, Range, Range];
	if (!callFree(tokens, table) || !callFree(tokens, fields)) return undefined;
	return {
		table: text(tokens, table[0], table[1]),
		fields: text(tokens, fields[0], fields[1]),
		close: call.close
	};
}

/** the argument ranges between the parentheses of a call, or undefined when they do not balance */
function argumentsOf(tokens: PhpToken[], open: number): Call | undefined {
	const args: Range[] = [];
	let start = open + 1;
	let depth = 0;
	for (let k = open + 1; k < tokens.length; k++) {
		const token = tokens[k];
		if (token === undefined) return undefined;
		if (token.t === 'T_COMMENT' || token.t === 'T_DOC_COMMENT') return undefined;
		const s = token.s;
		if (depth === 0 && (s === ',' || s === ')')) {
			const range = core(tokens, start, k - 1);
			if (range === undefined || isNamedOrSpread(tokens, range)) return undefined;
			args.push(range);
			if (s === ')') return { args, close: k };
			start = k + 1;
		} else if (['(', '[', '{', '${'].includes(s)) {
			depth++;
		} else if ([')', ']', '}'].includes(s)) {
			depth--;
		}
	}
	return undefined;
}

/** checks that every opening parenthesis in an argument follows `array`, so no call runs twice */
function callFree(tokens: PhpToken[], range: Range): boolean {
	for (let k = range[0]; k <= range[1]; k++) {
		if (tokens[k]?.s !== '(') continue;
		const before = previousSignificant(tokens, k);
		if (before < 0 || asciiLower(tokens[before]?.s ?? '') !== 'array') return false;
	}
	return true;
}

/** checks whether an argument starts with `...` or with `name:` */
function isNamedOrSpread(tokens: PhpToken[], range: Range): boolean {
	if (tokens[range[0]]?.s === '...') return true;
	const second = nextSignificant(tokens, range[0]);
	return second >= 0 && second <= range[1] && tokens[second]?.s === ':';
}

/** the first and last non-whitespace index in a range, or undefined when it has none */
function core(tokens: PhpToken[], from: number, to: number): Range | undefined {
	let first: number | undefined;
	let last = from;
	for (let k = from; k <= to; k++) {
		if (tokens[k]?.t === 'T_WHITESPACE') continue;
		first ??= k;
		last = k;
	}
	return first === undefined ? undefined : [first, last];
}

function text(tokens: PhpToken[], from: number, to: number): string {
	let out = '';
	for (let k = from; k <= to; k++) out += tokens[k]?.s ?? '';
	return out;
}

/** the nearest index after `index` that is not whitespace, or -1 */
function nextSignificant(tokens: PhpToken[], index: number): number {
	for (let k = index + 1; k < tokens.length; k++) {
		if (tokens[k]?.t !== 'T_WHITESPACE') return k;
	}
	return -1;
}

/** the nearest index before `index` that is not whitespace, or -1 */
function previousSignificant(tokens: PhpToken[], index: number): number {
	for (let k = index - 1; k >= 0; k--) {
		if (tokens[k]?.t !== 'T_WHITESPACE') return k;
	}
	return -1;
}

/** lowercases ASCII letters only, as PHP's strtolower does */
function asciiLower(text: string): string {
	return text.replace(/[A-Z]/g, (c) => c.toLowerCase());
}

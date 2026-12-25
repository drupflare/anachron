/**
 * Turns a Drupal 7 `Database::getConnection(target, key)->select(...)` into `db_select()`.
 *
 * This is the delivery-time form of the PHP `LegacyDbSelectRewriter`. A call with no comment in it,
 * no named or spread argument, at most two `getConnection()` arguments and one to three `select()`
 * arguments is replaced; any other call is left as written. The target and key become options of
 * `db_select()` and replace a same-named option. A call nested in an argument is left for a second
 * run, so the output of this rewrite is not a fixed point.
 * `tests/ts/legacy-db-select.test.ts` holds this port to the PHP class byte for byte.
 *
 * @module
 */
import { type PhpToken, tokenize } from './php-tokens.js';

/** the first and last token index of an argument, both non-whitespace */
type Range = [number, number];

/** the argument texts of one call and the index of its closing parenthesis */
type Invocation = { args: string[]; close: number };

/** rewrites every matching `getConnection()->select()` call of a PHP source */
export function rewriteDbSelect(source: string): string {
	const tokens = tokenize(source);
	const replace = new Map<number, string>();
	const claimed = new Set<number>();
	tokens.forEach((_token, index) => {
		if (claimed.has(index)) return;
		const call = match(tokens, index);
		if (call === undefined) return;
		for (let k = index; k <= call.close; k++) claimed.add(k);
		replace.set(index, replacement(call.connect, call.select));
		for (let k = index + 1; k <= call.close; k++) replace.set(k, '');
	});
	if (replace.size === 0) return source;
	return tokens.map((token, index) => replace.get(index) ?? token.s).join('');
}

/** matches `Database::getConnection(...)->select(...)` starting at a token */
function match(
	tokens: PhpToken[],
	index: number
): { connect: string[]; select: string[]; close: number } | undefined {
	if (!isDatabaseClass(tokens[index])) return undefined;
	const connect = invocation(tokens, index, '::', 'getconnection');
	if (connect === undefined || connect.args.length > 2) return undefined;
	const select = invocation(tokens, connect.close, '->', 'select');
	if (select === undefined || select.args.length < 1 || select.args.length > 3) return undefined;
	for (let k = index; k <= select.close; k++) {
		const t = tokens[k]?.t;
		if (t === 'T_COMMENT' || t === 'T_DOC_COMMENT') return undefined;
	}
	return { connect: connect.args, select: select.args, close: select.close };
}

/** checks for `Database` or `\Database`, the Drupal 7 global class, and not a namespaced one */
function isDatabaseClass(token: PhpToken | undefined): boolean {
	if (token === undefined) return false;
	const lower = asciiLower(token.s);
	return (
		(token.t === 'T_STRING' && lower === 'database') ||
		(token.t === 'T_NAME_FULLY_QUALIFIED' && lower === '\\database')
	);
}

/** reads `<operator> name(args)` after a token */
function invocation(
	tokens: PhpToken[],
	from: number,
	operator: string,
	name: string
): Invocation | undefined {
	const at = nextSignificant(tokens, from);
	if (at < 0 || tokens[at]?.s !== operator) return undefined;
	const word = nextSignificant(tokens, at);
	if (word < 0 || tokens[word]?.t !== 'T_STRING' || asciiLower(tokens[word]?.s ?? '') !== name) {
		return undefined;
	}
	const open = nextSignificant(tokens, word);
	if (open < 0 || tokens[open]?.s !== '(') return undefined;
	return argumentsOf(tokens, open);
}

/** the argument texts between the parentheses of a call, or undefined when they do not balance */
function argumentsOf(tokens: PhpToken[], open: number): Invocation | undefined {
	const segments: Range[] = [];
	let start = open + 1;
	let depth = 0;
	for (let k = open + 1; k < tokens.length; k++) {
		const s = tokens[k]?.s;
		if (depth === 0 && s === ',') {
			segments.push([start, k - 1]);
			start = k + 1;
		} else if (depth === 0 && s === ')') {
			segments.push([start, k - 1]);
			const args = argumentTexts(tokens, segments);
			return args === undefined ? undefined : { args, close: k };
		} else if (s !== undefined && ['(', '[', '{', '${'].includes(s)) {
			depth++;
		} else if (s === ')' || s === ']' || s === '}') {
			depth--;
		}
	}
	return undefined;
}

/** the text of each argument, or none for an empty pair of parentheses */
function argumentTexts(tokens: PhpToken[], segments: Range[]): string[] | undefined {
	const first = segments[0];
	if (segments.length === 1 && first !== undefined && core(tokens, first) === undefined) {
		return [];
	}
	const texts: string[] = [];
	for (const segment of segments) {
		const range = core(tokens, segment);
		if (range === undefined || isNamedOrSpread(tokens, range)) return undefined;
		texts.push(text(tokens, range[0], range[1]));
	}
	return texts;
}

/** checks whether an argument starts with `...` or with `name:` */
function isNamedOrSpread(tokens: PhpToken[], range: Range): boolean {
	if (tokens[range[0]]?.s === '...') return true;
	const second = nextSignificant(tokens, range[0]);
	return second >= 0 && second <= range[1] && tokens[second]?.s === ':';
}

/** builds the `db_select()` call from the two argument lists */
function replacement(connect: string[], select: string[]): string {
	const [table, alias = 'null', options] = select as [string, string?, string?];
	let opts = options;
	if (connect.length > 0) {
		const target = connect[0] ?? "'default'";
		const key = connect[1] ?? 'null';
		const pair = `'target' => ${target}, 'key' => ${key}`;
		opts = opts === undefined ? `[${pair}]` : `[...(${opts}), ${pair}]`;
	}
	const args = [table];
	if (opts !== undefined) {
		args.push(alias, opts);
	} else if (select.length > 1) {
		args.push(alias);
	}
	return `db_select(${args.join(', ')})`;
}

/** the first and last non-whitespace index in a range, or undefined when it has none */
function core(tokens: PhpToken[], range: Range): Range | undefined {
	let first: number | undefined;
	let last = range[0];
	for (let k = range[0]; k <= range[1]; k++) {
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

/** lowercases ASCII letters only, as PHP's strtolower does */
function asciiLower(text: string): string {
	return text.replace(/[A-Z]/g, (c) => c.toLowerCase());
}

/**
 * Swaps the arguments of a Symfony 2 to 4 `->dispatch($name, $event)` call to the Symfony 7 order.
 *
 * This is the delivery-time form of the PHP `LegacyDispatchRewriter`. A call with two arguments
 * where the first is a string literal or `Name::CONSTANT` and the second is not `null` is swapped.
 * Whitespace stays where it was. Only whitespace is trimmed from an argument, so a comment next to
 * the event name blocks the swap, as it does in PHP. A dispatch nested in the second argument is
 * left for a second run, so the output of this rewrite is not a fixed point.
 * `tests/ts/legacy-dispatch.test.ts` holds this port to the PHP class byte for byte.
 *
 * @module
 */
import { type PhpToken, tokenize } from './php-tokens.js';

/** the first and last token index of an argument, both non-whitespace */
type Range = [number, number];

const CLASS_NAMES = new Set(['T_STRING', 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_STATIC']);

/** rewrites every matching dispatch call of a PHP source */
export function rewriteDispatch(source: string): string {
	const tokens = tokenize(source);
	const replace = new Map<number, string>();
	const claimed = new Set<number>();
	tokens.forEach((_token, index) => {
		if (claimed.has(index) || !isMethodDispatch(tokens, index)) return;
		const call = argumentsOf(tokens, nextNonSpace(tokens, index));
		if (call === undefined || call.segments.length !== 2) return;
		const first = core(tokens, ...(call.segments[0] as Range));
		const second = core(tokens, ...(call.segments[1] as Range));
		if (
			first === undefined ||
			second === undefined ||
			!isEventName(tokens, first) ||
			isNull(tokens, second)
		) {
			return;
		}
		for (let k = index; k <= call.close; k++) claimed.add(k);
		const [firstFrom, firstTo] = first;
		const [secondFrom, secondTo] = second;
		replace.set(firstFrom, text(tokens, secondFrom, secondTo));
		replace.set(secondFrom, text(tokens, firstFrom, firstTo));
		for (let k = firstFrom + 1; k <= firstTo; k++) replace.set(k, '');
		for (let k = secondFrom + 1; k <= secondTo; k++) replace.set(k, '');
	});
	if (replace.size === 0) return source;
	return tokens.map((token, index) => replace.get(index) ?? token.s).join('');
}

/** checks for `dispatch(` after an object or nullsafe arrow, in any letter case */
function isMethodDispatch(tokens: PhpToken[], index: number): boolean {
	const token = tokens[index];
	if (token?.t !== 'T_STRING' || asciiLower(token.s) !== 'dispatch') return false;
	const prev = previousNonSpace(tokens, index);
	const open = nextNonSpace(tokens, index);
	return (
		prev >= 0 &&
		(tokens[prev]?.t === 'T_OBJECT_OPERATOR' ||
			tokens[prev]?.t === 'T_NULLSAFE_OBJECT_OPERATOR') &&
		open >= 0 &&
		tokens[open]?.t === '('
	);
}

/** the top-level comma-separated ranges of a call and the index of its closing parenthesis */
function argumentsOf(
	tokens: PhpToken[],
	open: number
): { segments: Range[]; close: number } | undefined {
	const segments: Range[] = [];
	let start = open + 1;
	let depth = 0;
	for (let k = open + 1; k < tokens.length; k++) {
		const t = tokens[k]?.t;
		if (depth === 0 && t === ',') {
			segments.push([start, k - 1]);
			start = k + 1;
		} else if (depth === 0 && t === ')') {
			segments.push([start, k - 1]);
			return { segments, close: k };
		} else if (opens(t)) {
			depth++;
		} else if (t === ')' || t === ']' || t === '}') {
			depth--;
		}
	}
	return undefined;
}

function opens(t: string | undefined): boolean {
	return (
		t === '(' ||
		t === '[' ||
		t === '{' ||
		t === 'T_CURLY_OPEN' ||
		t === 'T_DOLLAR_OPEN_CURLY_BRACES'
	);
}

/** the first and last non-whitespace index in a range, or undefined for an empty one */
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

/** one constant encapsed string, or `Name::CONSTANT`, and nothing else */
function isEventName(tokens: PhpToken[], range: Range): boolean {
	const parts = significant(tokens, range);
	if (parts.length === 1) return tokens[parts[0] as number]?.t === 'T_CONSTANT_ENCAPSED_STRING';
	if (parts.length !== 3) return false;
	const [name, operator, constant] = parts.map((k) => tokens[k]);
	return (
		CLASS_NAMES.has(name?.t ?? '') &&
		operator?.t === 'T_DOUBLE_COLON' &&
		constant?.t === 'T_STRING'
	);
}

/** the literal `null` in any letter case, and nothing else */
function isNull(tokens: PhpToken[], range: Range): boolean {
	const parts = significant(tokens, range);
	const only = tokens[parts[0] as number];
	return parts.length === 1 && only?.t === 'T_STRING' && asciiLower(only.s) === 'null';
}

/** the indexes of the tokens in a range that are not whitespace */
function significant(tokens: PhpToken[], range: Range): number[] {
	const parts: number[] = [];
	for (let k = range[0]; k <= range[1]; k++) {
		if (tokens[k]?.t !== 'T_WHITESPACE') parts.push(k);
	}
	return parts;
}

function text(tokens: PhpToken[], from: number, to: number): string {
	let out = '';
	for (let k = from; k <= to; k++) out += tokens[k]?.s ?? '';
	return out;
}

/** the nearest index before `index` that is not whitespace, or -1 */
function previousNonSpace(tokens: PhpToken[], index: number): number {
	for (let k = index - 1; k >= 0; k--) {
		if (tokens[k]?.t !== 'T_WHITESPACE') return k;
	}
	return -1;
}

/** the nearest index after `index` that is not whitespace, or -1 */
function nextNonSpace(tokens: PhpToken[], index: number): number {
	for (let k = index + 1; k < tokens.length; k++) {
		if (tokens[k]?.t !== 'T_WHITESPACE') return k;
	}
	return -1;
}

/** lowercases ASCII letters only, as PHP's strtolower does */
function asciiLower(text: string): string {
	return text.replace(/[A-Z]/g, (c) => c.toLowerCase());
}

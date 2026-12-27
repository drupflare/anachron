/**
 * Rewrites `create_function()` calls to static closures, at delivery time.
 *
 * This is the TypeScript form of the create_function sites in the PHP `SyntaxRewriter`; the rest of
 * that class is in `syntax-rewriter.ts`, which calls `createFunctionSites`. A call
 * whose two arguments are literals becomes a static closure with the same code. A double quoted
 * body may interpolate `$name` or `{$name}`; each interpolation becomes a concatenation inside the
 * single quoted literal it sits in, and the variables are passed with `use`. A call that cannot be
 * shown safe goes to the refusal list and calls `legacy_create_function()`, which runs a gettext
 * plural rule or a literal prefix and throws for anything else. The PHP class is the reference;
 * `tests/ts/create-function.test.ts` holds this port to its output byte for byte.
 *
 * @module
 */
import { type PhpToken, tokenize } from './php-tokens.js';

/** one call that could not become a closure, with the line it is on and why */
export type CreateFunctionRefused = { line: number; reason: string };

/** the rewritten source and the calls that stayed */
export type CreateFunctionResult = { code: string; refused: CreateFunctionRefused[] };

const NOT_LITERAL = 'a create_function call with an argument that is not a string literal';
const OUTSIDE_LITERAL =
	'a create_function call that interpolates a value outside a single-quoted literal of its code';
const BESIDE_OPERATOR =
	'a create_function call that interpolates a value beside an operator that ' +
	'binds tighter than concatenation';
const MORE_THAN_VARIABLE =
	'a create_function call whose string interpolates more than a plain variable';
const NOT_CAPTURABLE =
	'a create_function call that interpolates $this, a superglobal or a parameter';

const NOT_CAPTURED = new Set([
	'this',
	'GLOBALS',
	'_COOKIE',
	'_ENV',
	'_FILES',
	'_GET',
	'_POST',
	'_REQUEST',
	'_SERVER',
	'_SESSION'
]);

/** neighbours that bind looser than the dot, so a concatenation cannot regroup them */
const CONCAT_BEFORE = new Set([
	'(',
	'[',
	',',
	';',
	'{',
	'}',
	'=',
	'.',
	'.=',
	'?',
	':',
	'=>',
	'&&',
	'||',
	'??',
	'??=',
	'==',
	'===',
	'!=',
	'!==',
	'<>',
	'<',
	'>',
	'<=',
	'>=',
	'<=>',
	'and',
	'or',
	'xor',
	'return',
	'echo'
]);
const CONCAT_AFTER = new Set([
	')',
	']',
	',',
	';',
	'.',
	':',
	'?',
	'=>',
	'}',
	'&&',
	'||',
	'??',
	'==',
	'===',
	'!=',
	'!==',
	'<>',
	'<',
	'>',
	'<=',
	'>=',
	'<=>',
	'and',
	'or',
	'xor'
]);

const SPACE = ['T_WHITESPACE'];
const SKIPPED = ['T_WHITESPACE', 'T_COMMENT', 'T_DOC_COMMENT'];
const CALL_PREFIXES = [
	'T_OBJECT_OPERATOR',
	'T_NULLSAFE_OBJECT_OPERATOR',
	'T_DOUBLE_COLON',
	'T_FUNCTION'
];

type Body = { code: string; vars: string[] };
type Built = { closure: string } | { reason: string };

/** rewrites the create_function calls in a source, and lists the ones it leaves */
export function rewriteCreateFunction(source: string): CreateFunctionResult {
	const tokens = tokenize(source);
	const refused: CreateFunctionRefused[] = [];
	const replace = createFunctionSites(tokens, refused);
	if (replace.size === 0) return { code: source, refused };
	const code = tokens.map((token, index) => replace.get(index) ?? token.s).join('');
	return { code, refused };
}

/**
 * The replacement at each create_function call: the closure at the name's index and '' at each
 * later token of the call. A call that stays is appended to `refused`.
 */
export function createFunctionSites(
	tokens: PhpToken[],
	refused: CreateFunctionRefused[]
): Map<number, string> {
	const replace = new Map<number, string>();

	tokens.forEach((token, index) => {
		if (token.t !== 'T_STRING' || token.s.toLowerCase() !== 'create_function') return;
		const prev = nextIndex(tokens, index, -1, SPACE);
		if (prev >= 0 && CALL_PREFIXES.includes(tokens[prev]!.t)) return;
		const open = nextIndex(tokens, index, 1, SPACE);
		if (open < 0 || tokens[open]!.t !== '(') return;

		let end = open + 1;
		let depth = 0;
		while (end < tokens.length) {
			if (tokens[end]!.t === '(') {
				depth++;
			} else if (tokens[end]!.t === ')') {
				if (depth === 0) break;
				depth--;
			}
			end++;
		}
		const args = tokens.slice(open + 1, end).filter((t) => t.t !== 'T_WHITESPACE');
		if (end >= tokens.length) {
			refused.push({ line: token.line, reason: 'an unclosed create_function call' });
			return;
		}
		const built = closureOf(args);
		if (!('closure' in built)) {
			// the helper runs the body shapes it can read and throws for the rest
			refused.push({ line: token.line, reason: built.reason });
			replace.set(index, 'legacy_create_function');
			return;
		}
		const original = tokens
			.slice(index, end + 1)
			.map((t) => t.s)
			.join('');
		const pad = count(original, '\n') - count(built.closure, '\n');
		replace.set(index, built.closure + '\n'.repeat(Math.max(0, pad)));
		for (let k = index + 1; k <= end; k++) replace.set(k, '');
	});
	return replace;
}

/** the index of the nearest token whose kind is not in `skip`, moving by `step`, or -1 */
function nextIndex(tokens: PhpToken[], index: number, step: 1 | -1, skip: string[]): number {
	for (let k = index + step; k >= 0 && k < tokens.length; k += step) {
		if (!skip.includes(tokens[k]!.t)) return k;
	}
	return -1;
}

function count(text: string, needle: string): number {
	return text.split(needle).length - 1;
}

/** the closure for the tokens between a call's parentheses, or why it stays */
function closureOf(args: PhpToken[]): Built {
	const groups: PhpToken[][] = [[]];
	for (const arg of args) {
		if (arg.t === ',') groups.push([]);
		else groups[groups.length - 1]!.push(arg);
	}
	if (groups.length !== 2) return { reason: NOT_LITERAL };
	const params = literalValue(groups[0]!);
	if (params === null) return { reason: NOT_LITERAL };
	const body = bodyOf(groups[1]!);
	if ('reason' in body) return body;

	const names = /\$([A-Za-z_\u0080-￿][A-Za-z0-9_\u0080-￿]*)/g;
	const declared = [...params.matchAll(names)].map((m) => m[1]);
	if (body.vars.some((name) => NOT_CAPTURED.has(name) || declared.includes(name))) {
		return { reason: NOT_CAPTURABLE };
	}
	const uses = body.vars.map((name) => `$${name}`);
	const use = uses.length === 0 ? '' : ` use (${uses.join(', ')})`;
	return { closure: `static function (${params})${use} {${body.code}}` };
}

/** the code of a body argument, and the variables it interpolates, or why it stays */
function bodyOf(group: PhpToken[]): Body | { reason: string } {
	const literal = literalValue(group);
	if (literal !== null) return { code: literal, vars: [] };
	const last = group.length - 1;
	if (last < 1 || group[0]!.t !== '"' || group[last]!.t !== '"') return { reason: NOT_LITERAL };

	let text = '';
	const points: [number, string][] = [];
	const middle = group.slice(1, -1);
	for (let i = 0; i < middle.length; i++) {
		const token = middle[i]!;
		if (token.t === 'T_ENCAPSED_AND_WHITESPACE') {
			const piece = decodeDouble(token.s);
			if (piece === null) return { reason: NOT_LITERAL };
			text += piece;
		} else if (token.t === 'T_VARIABLE' && !continuesVariable(middle[i + 1])) {
			points.push([text.length, token.s.slice(1)]);
		} else if (
			token.t === 'T_CURLY_OPEN' &&
			middle[i + 1]?.t === 'T_VARIABLE' &&
			middle[i + 2]?.t === '}'
		) {
			points.push([text.length, middle[i + 1]!.s.slice(1)]);
			i += 2;
		} else {
			return { reason: MORE_THAN_VARIABLE };
		}
	}
	const refusal = pointsInLiterals(text, points);
	if (refusal !== null) return { reason: refusal };

	let code = '';
	let from = 0;
	for (const [at, name] of points) {
		code += text.slice(from, at) + "' . $" + name + " . '";
		from = at;
	}
	return { code: code + text.slice(from), vars: [...new Set(points.map((p) => p[1]))] };
}

/** the value of a group that is one literal, or null */
function literalValue(group: PhpToken[]): string | null {
	if (group.length !== 1 || group[0]!.t !== 'T_CONSTANT_ENCAPSED_STRING') return null;
	return decodeLiteral(group[0]!.s);
}

/** the value of a string literal as written, quotes included; null for an escape not decoded */
function decodeLiteral(raw: string): string | null {
	const inner = raw.slice(1, -1);
	if (raw[0] !== "'") return decodeDouble(inner);
	return inner.replace(/\\([\\'])/g, '$1');
}

/** the value of a double quoted text without interpolation; null for an escape not decoded */
function decodeDouble(text: string): string | null {
	let decodable = true;
	const value = text.replace(/\\(.?)/gs, (_match, c: string) => {
		if (c === '\\' || c === '$' || c === '"') return c;
		if (/^[ntrvef0-7xu]$/.test(c)) decodable = false;
		return '\\' + c;
	});
	return decodable ? value : null;
}

/** whether a simple variable in a string is followed by an offset or a property */
function continuesVariable(next: PhpToken | undefined): boolean {
	return (
		next?.t === '[' ||
		next?.t === 'T_OBJECT_OPERATOR' ||
		next?.t === 'T_NULLSAFE_OBJECT_OPERATOR'
	);
}

/** the refusal for an interpolation that is not safe in the body, or null when all are */
function pointsInLiterals(text: string, points: [number, string][]): string | null {
	const prefix = '<?php ';
	const tokens = tokenize(prefix + text);
	const spans: [number, number][] = [];
	let at = 0;
	for (const token of tokens) {
		spans.push([at, at + token.s.length]);
		at += token.s.length;
	}
	for (const [offset] of points) {
		const pos = offset + prefix.length;
		const k = spans.findIndex(([from, to]) => from < pos && pos < to);
		const literal = k < 0 ? undefined : tokens[k];
		if (
			literal?.t !== 'T_CONSTANT_ENCAPSED_STRING' ||
			!literal.s.startsWith("'") ||
			!literal.s.endsWith("'") ||
			text[offset - 1] === '\\'
		) {
			return OUTSIDE_LITERAL;
		}
		if (
			!joinsCleanly(nextSignificant(tokens, k, -1), true) ||
			!joinsCleanly(nextSignificant(tokens, k, 1), false)
		) {
			return BESIDE_OPERATOR;
		}
	}
	return null;
}

/** the nearest token that is not whitespace or a comment, moving by `step` */
function nextSignificant(tokens: PhpToken[], index: number, step: 1 | -1): PhpToken | undefined {
	const k = nextIndex(tokens, index, step, SKIPPED);
	return k < 0 ? undefined : tokens[k];
}

/** whether a neighbour of a concatenated literal keeps the grouping */
function joinsCleanly(neighbour: PhpToken | undefined, before: boolean): boolean {
	if (neighbour === undefined) return true;
	if (neighbour.t === 'T_OPEN_TAG' || neighbour.t === 'T_CLOSE_TAG') return true;
	return (before ? CONCAT_BEFORE : CONCAT_AFTER).has(neighbour.s.toLowerCase());
}

/**
 * Rewrites the PHP 8 source forms that anachron's PHP `SyntaxRewriter` handles, at delivery time.
 *
 * This is the TypeScript form of that class. It rewrites curly string offsets to brackets, the
 * REQUEST_TIME and NODE_NEW_LIMIT constants to expressions (with a null check for a default), an
 * `array` type on the parameters a caller names, calls to helpers PHP 8 made fatal to their
 * `legacy_` versions, and the argument array of `call_user_func_array()` to
 * `legacy_positional()`, and drops the reference marker from an assignment into `$form_state`
 * and casts a `t()` array key to a string. The create_function sites come from `create-function.ts`.
 * A deprecation pass runs on the result when asked.
 *
 * Each replacement stays on its line, so the line count holds. A use that cannot be rewritten
 * stays as written and goes to `refused`. `tests/ts/syntax-rewriter.test.ts` holds this port to
 * the PHP class byte for byte, refusal lists included.
 *
 * @module
 */
import { createFunctionSites } from './create-function.js';
import { type DeprecationOptions, rewriteDeprecations } from './deprecations.js';
import { type PhpToken, tokenize } from './php-tokens.js';

/** one use that was left as written, with the line it is on and why */
export type SyntaxRefused = { line: number; reason: string };

/**
 * What the PHP constructor takes. `requestTime` is the expression for REQUEST_TIME, and an absent
 * value leaves the constant alone. `untypedParameters` names the parameters whose `array` type is
 * dropped. `deprecations` runs the deprecation pass on the output when present. `legacyCalls` adds
 * lowercase function names to the built-in list whose calls go to their `legacy_` helper.
 */
export type SyntaxOptions = {
	requestTime?: string;
	untypedParameters?: readonly string[];
	deprecations?: DeprecationOptions;
	legacyCalls?: readonly string[];
	/** a comparison with a number literal answers as PHP 7 did, for code written to run there */
	numericComparisons?: boolean;
};

/** the rewritten source and the uses that stayed */
export type SyntaxResult = { code: string; refused: SyntaxRefused[] };

type Default = { token: number; name: string; line: number; expression: string };

// the time constants whose uses become an expression; NODE_NEW_LIMIT is a Drupal 7 define per request
const TIME_CONSTANTS = ['REQUEST_TIME', 'NODE_NEW_LIMIT'];
const NODE_NEW_LIMIT_CALL = '\\anachron_node_new_limit()';

// the array functions a Drupal 7 tree calls, which PHP 8 throws on where PHP 7 warned for a null;
// array_multisort is out because its by-reference variadic arguments cannot pass through a helper
export const D7_ARRAY_CALLS = [
	'array_chunk',
	'array_column',
	'array_combine',
	'array_count_values',
	'array_diff',
	'array_diff_assoc',
	'array_diff_key',
	'array_fill_keys',
	'array_filter',
	'array_flip',
	'array_intersect',
	'array_intersect_key',
	'array_is_list',
	'array_key_first',
	'array_key_last',
	'array_map',
	'array_merge_recursive',
	'array_pad',
	'array_pop',
	'array_product',
	'array_push',
	'array_rand',
	'array_reduce',
	'array_replace',
	'array_replace_recursive',
	'array_reverse',
	'array_search',
	'array_shift',
	'array_slice',
	'array_splice',
	'array_sum',
	'array_unique',
	'array_unshift',
	'array_walk',
	'array_walk_recursive',
	'arsort',
	'asort',
	'current',
	'end',
	// not an array function: Drupal 7 code tests what t() returned, which is now an object
	'is_string',
	'htmlspecialchars',
	'htmlentities',
	'htmlspecialchars_decode',
	'html_entity_decode',
	'strpos',
	'stripos',
	'strrpos',
	'strripos',
	'strstr',
	'stristr',
	'strrchr',
	'key',
	'krsort',
	'ksort',
	'max',
	'min',
	'natcasesort',
	'natsort',
	'next',
	'prev',
	'reset',
	'rsort',
	'shuffle',
	'sizeof',
	'sort',
	// not an array function: Drupal 7 code uses what t() returned as an array key
	't',
	'uasort',
	'uksort',
	'usort'
];

const LEGACY_CALLS = [
	'count',
	'implode',
	'in_array',
	'array_keys',
	'array_values',
	'array_merge',
	'array_key_exists',
	'fgetcsv',
	'fgets',
	'fread',
	'fwrite',
	'fclose',
	'set_error_handler'
];

// a name after one of these is a member or a declaration, not a call of a plain function
const MEMBER_KINDS = [
	'T_OBJECT_OPERATOR',
	'T_NULLSAFE_OBJECT_OPERATOR',
	'T_DOUBLE_COLON',
	'T_FUNCTION',
	'T_USE'
];
const NOT_A_CALL = [...MEMBER_KINDS, 'T_NEW', 'T_CONST', 'T_NAMESPACE'];

const CLASS_KINDS = ['T_CLASS', 'T_INTERFACE', 'T_TRAIT', 'T_ENUM'];
const TYPE_KINDS = ['T_ARRAY', 'T_STRING', 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED'];
const PROMOTED_KINDS = ['T_PUBLIC', 'T_PROTECTED', 'T_PRIVATE', 'T_READONLY'];
const OFFSET_ARROWS = ['T_OBJECT_OPERATOR', 'T_NULLSAFE_OBJECT_OPERATOR'];
const SKIPPED = ['T_WHITESPACE', 'T_COMMENT', 'T_DOC_COMMENT'];

/** keywords after which a new expression starts, and tokens that end one */
const EXPRESSION_STARTS = [
	';',
	',',
	'T_OPEN_TAG',
	'T_CLOSE_TAG',
	'T_INLINE_HTML',
	'T_RETURN',
	'T_ECHO',
	'T_PRINT',
	'T_CASE',
	'T_YIELD',
	'T_THROW',
	'T_LOGICAL_AND',
	'T_LOGICAL_OR',
	'T_LOGICAL_XOR'
];

/** assignments and the array arrow, which bind looser than a ternary */
const ASSIGNMENTS = [
	'=',
	'+=',
	'-=',
	'*=',
	'/=',
	'.=',
	'%=',
	'&=',
	'|=',
	'^=',
	'<<=',
	'>>=',
	'**=',
	'??=',
	'=>'
];

/** what a `?` follows when it marks a nullable type and not a ternary */
const BEFORE_TYPE = [
	'(',
	',',
	':',
	'|',
	'public',
	'protected',
	'private',
	'static',
	'readonly',
	'var'
];

/** the rewrites the PHP constructor and `rewrite()` make, in one call */
export function rewriteSyntax(source: string, options: SyntaxOptions = {}): SyntaxResult {
	const tokens = tokenize(source);
	const refused: SyntaxRefused[] = [];
	const replace = new Map<number, string>();
	// PHP's array union keeps the left entry on a clash, so the earlier sites win
	const adopt = (sites: Map<number, string>): void => {
		for (const [index, text] of sites) if (!replace.has(index)) replace.set(index, text);
	};
	adopt(requestTimeSites(tokens, options.requestTime, refused));
	adopt(createFunctionSites(tokens, refused));
	adopt(untypedSites(tokens, options.untypedParameters ?? []));
	adopt(legacyCallSites(tokens, options.legacyCalls ?? []));
	adopt(formStateReferenceSites(tokens));
	adopt(translatedKeySites(tokens));
	const [before, after] = positionalSites(tokens);
	adopt(autoloadSites(tokens, after));
	ternarySites(tokens, before, after);
	if (options.numericComparisons) comparisonSites(tokens, before, after);

	tokens.forEach((token, index) => {
		if (token.t !== '{' || index === 0 || !startsOffset(tokens, index, replace)) return;
		const close = closingBrace(tokens, index);
		if (close === null || !isExpression(tokens, index + 1, close)) return;
		replace.set(index, '[');
		replace.set(close, ']');
	});

	let code = source;
	if (replace.size > 0 || before.size > 0 || after.size > 0) {
		code = tokens
			.map(
				(token, index) =>
					(before.get(index) ?? '') +
					(replace.get(index) ?? token.s) +
					(after.get(index) ?? '')
			)
			.join('');
	}
	if (options.deprecations !== undefined) {
		const done = rewriteDeprecations(code, options.deprecations);
		code = done.code;
		refused.push(...done.refused);
	}
	return { code, refused };
}

/** the kind PHP's tokenizer gives a token, where this tokenizer's kind differs */
function kind(token: PhpToken): string {
	if (token.s === '...') return 'T_ELLIPSIS';
	if (token.t === 'T_KW') {
		const word = token.s.toLowerCase();
		if (word === 'fn') return 'T_FN';
		if (word === 'readonly') return 'T_READONLY';
	}
	return token.t;
}

/** whether PHP gives the token as a plain string rather than an array */
function isString(token: PhpToken): boolean {
	return token.s !== '...' && (token.t === 'op' || token.t.length === 1);
}

function isReferenceOrSpread(token: PhpToken): boolean {
	const k = kind(token);
	return k === 'T_AMPERSAND' || k === 'T_ELLIPSIS';
}

function opens(token: PhpToken): boolean {
	const k = kind(token);
	return token.t === '{' || k === 'T_CURLY_OPEN' || k === 'T_DOLLAR_OPEN_CURLY_BRACES';
}

/** ASCII-only lowercase, as PHP's strtolower() is */
function asciiLower(text: string): string {
	return text.replace(/[A-Z]/g, (c) => c.toLowerCase());
}

function previousNonSpace(tokens: PhpToken[], index: number): number {
	for (let k = index - 1; k >= 0; k--) {
		if (tokens[k]!.t !== 'T_WHITESPACE') return k;
	}
	return -1;
}

function nextNonSpace(tokens: PhpToken[], index: number): number {
	for (let k = index + 1; k < tokens.length; k++) {
		if (tokens[k]!.t !== 'T_WHITESPACE') return k;
	}
	return -1;
}

/** the REQUEST_TIME uses and the expression each becomes, with the defaults that get a null check */
function requestTimeSites(
	tokens: PhpToken[],
	requestTime: string | undefined,
	refused: SyntaxRefused[]
): Map<number, string> {
	const replace = new Map<number, string>();
	if (requestTime === undefined) return replace;
	const braces: string[] = [];
	const parens: (number | null)[] = [];
	const defaults = new Map<number, Default[]>();
	let awaitBody: Default[] | null = null;
	let pending: string | null = null;
	let isConst = false;
	let constant: string | null = null;

	for (let index = 0; index < tokens.length; index++) {
		const token = tokens[index]!;
		if (isString(token)) {
			if (token.t === '(') {
				parens.push(opensParameters(tokens, index) ? index : null);
			} else if (token.t === ')') {
				const closed = parens.pop() ?? null;
				const found = closed === null ? undefined : defaults.get(closed);
				if (closed !== null && found !== undefined) {
					awaitBody = found;
					defaults.delete(closed);
				}
			} else if (token.t === '{') {
				braces.push(pending ?? 'other');
				pending = null;
				if (awaitBody !== null) {
					let inserts = '';
					for (const d of awaitBody) {
						replace.set(d.token, 'null');
						inserts += ` if (${d.name} === null) { ${d.name} = ${d.expression}; }`;
					}
					replace.set(index, '{' + inserts);
					awaitBody = null;
				}
			} else if (token.t === '}') {
				braces.pop();
			} else if (token.t === ';') {
				for (const d of awaitBody ?? []) {
					refused.push({ line: d.line, reason: 'a parameter default' });
				}
				awaitBody = null;
				pending = null;
				isConst = false;
			}
			continue;
		}

		const k = kind(token);
		if (k === 'T_CURLY_OPEN' || k === 'T_DOLLAR_OPEN_CURLY_BRACES') {
			braces.push('other');
		} else if (CLASS_KINDS.includes(k)) {
			const prev = previousNonSpace(tokens, index);
			if (prev < 0 || kind(tokens[prev]!) !== 'T_DOUBLE_COLON') pending = 'class';
		} else if (k === 'T_FUNCTION') {
			pending = 'function';
		} else if (k === 'T_CONST') {
			isConst = true;
		} else if ((constant = timeConstantAt(tokens, index)) !== null) {
			const expression = constant === 'NODE_NEW_LIMIT' ? NODE_NEW_LIMIT_CALL : requestTime;
			const open = innermostParameters(parens);
			const name = !isConst && open !== null ? directDefault(tokens, index, open) : null;
			if (open !== null && name !== null) {
				const list = defaults.get(open) ?? [];
				list.push({ token: index, name, line: token.line, expression });
				defaults.set(open, list);
				continue;
			}
			let reason: string | null = null;
			if (isConst) reason = 'a constant declaration';
			else if (open !== null) reason = 'a parameter default';
			else if (braces[braces.length - 1] === 'class')
				reason = 'a class body outside a method';
			if (reason === null) replace.set(index, expression);
			else refused.push({ line: token.line, reason });
		}
	}
	return replace;
}

/** the time constant the token at an index is a use of, or null */
function timeConstantAt(tokens: PhpToken[], index: number): string | null {
	for (const name of TIME_CONSTANTS) {
		if (isTimeConstant(tokens, index, name)) return name;
	}
	return null;
}

/** whether the token at an index is the named time constant, not a member, a name or a label */
function isTimeConstant(tokens: PhpToken[], index: number, name: string): boolean {
	const token = tokens[index]!;
	const k = kind(token);
	const expected = k === 'T_STRING' ? name : k === 'T_NAME_FULLY_QUALIFIED' ? `\\${name}` : null;
	if (expected === null || token.s !== expected) return false;
	const prev = previousNonSpace(tokens, index);
	if (prev >= 0 && [...MEMBER_KINDS, 'T_CONST', 'T_NAMESPACE'].includes(kind(tokens[prev]!))) {
		return false;
	}
	let next = index + 1;
	while (next < tokens.length && tokens[next]!.t === 'T_WHITESPACE') next++;
	const after = tokens[next];
	if (after?.t === '(') return false;
	return !(after?.t === ':' && prev >= 0 && ['(', ','].includes(tokens[prev]!.t));
}

/** the variable of a parameter whose whole default is the token at an index, or null */
function directDefault(tokens: PhpToken[], index: number, open: number): string | null {
	const arrow = previousNonSpace(tokens, open);
	if (arrow >= 0 && kind(tokens[arrow]!) === 'T_FN') return null;
	const equals = previousNonSpace(tokens, index);
	if (equals < 0 || tokens[equals]!.t !== '=') return null;
	const variable = previousNonSpace(tokens, equals);
	if (variable < 0 || kind(tokens[variable]!) !== 'T_VARIABLE') return null;
	let before = previousNonSpace(tokens, variable);
	while (before >= 0 && isReferenceOrSpread(tokens[before]!)) {
		before = previousNonSpace(tokens, before);
	}
	if (
		before < 0 ||
		!['(', ','].includes(tokens[before]!.t) ||
		typeBefore(tokens, variable).length > 0
	) {
		return null;
	}
	const after = nextNonSpace(tokens, index);
	if (after < 0 || ![',', ')'].includes(tokens[after]!.t)) return null;
	return tokens[variable]!.s;
}

/** whether the parenthesis at an index opens a parameter list */
function opensParameters(tokens: PhpToken[], open: number): boolean {
	const prev = previousNonSpace(tokens, open);
	if (prev < 0 || isString(tokens[prev]!)) return false;
	const k = kind(tokens[prev]!);
	if (k === 'T_FUNCTION' || k === 'T_FN') return true;
	let before = previousNonSpace(tokens, prev);
	if (before >= 0 && isReferenceOrSpread(tokens[before]!)) {
		before = previousNonSpace(tokens, before);
	}
	return before >= 0 && !isString(tokens[before]!) && kind(tokens[before]!) === 'T_FUNCTION';
}

/** the innermost open parenthesis that opens a parameter list, or null */
function innermostParameters(parens: (number | null)[]): number | null {
	for (let k = parens.length - 1; k >= 0; k--) {
		const open = parens[k];
		if (typeof open === 'number') return open;
	}
	return null;
}

/** the type tokens to drop, and a reference marker in a method, for each named parameter that holds `array` */
function untypedSites(tokens: PhpToken[], names: readonly string[]): Map<number, string> {
	const replace = new Map<number, string>();
	if (names.length === 0) return replace;
	const methods = methodParameterLists(tokens);
	const variables = names.map((name) => `$${name}`);
	const parens: (number | null)[] = [];
	tokens.forEach((token, index) => {
		if (token.t === '(') {
			parens.push(opensParameters(tokens, index) ? index : null);
			return;
		}
		if (token.t === ')') {
			parens.pop();
			return;
		}
		const top = parens[parens.length - 1];
		if (
			kind(token) !== 'T_VARIABLE' ||
			!variables.includes(token.s) ||
			typeof top !== 'number'
		) {
			return;
		}
		const type = typeBefore(tokens, index);
		const amp = referenceMarker(tokens, index);
		if (amp !== null && methods.has(top)) replace.set(amp, '');
		const holdsArray = type.some((i) => kind(tokens[i]!) === 'T_ARRAY');
		if (holdsArray) for (const i of type) replace.set(i, '');
	});
	return replace;
}

/** the type tokens before a variable, up to the previous comma or parenthesis; [] if not a type */
function typeBefore(tokens: PhpToken[], variable: number): number[] {
	const type: number[] = [];
	for (let k = variable - 1; k >= 0; k--) {
		const token = tokens[k]!;
		if (token.t === 'T_WHITESPACE') continue;
		if (isReferenceOrSpread(token)) continue;
		if (token.t === '(' || token.t === ',') break;
		if (token.t !== '?' && token.t !== '|' && !TYPE_KINDS.includes(kind(token))) return [];
		type.push(k);
	}
	return type;
}

/** the index of each parenthesis that opens the parameter list of a method in a class body */
function methodParameterLists(tokens: PhpToken[]): Set<number> {
	const lists = new Set<number>();
	const bodies: boolean[] = [];
	let classHead = false;
	let inClass = false;
	tokens.forEach((token, index) => {
		const k = kind(token);
		if (token.t === '{') {
			bodies.push(classHead);
			classHead = false;
		} else if (token.t === '}') {
			bodies.pop();
		} else if (token.t === ';') {
			classHead = false;
		} else if (k === 'T_CURLY_OPEN' || k === 'T_DOLLAR_OPEN_CURLY_BRACES') {
			bodies.push(false);
		} else if (CLASS_KINDS.includes(k)) {
			const prev = previousNonSpace(tokens, index);
			classHead = prev < 0 || kind(tokens[prev]!) !== 'T_DOUBLE_COLON';
		} else if (k === 'T_FUNCTION' || k === 'T_FN') {
			inClass = k === 'T_FUNCTION' && bodies[bodies.length - 1] === true;
		} else if (token.t === '(' && inClass && opensParameters(tokens, index)) {
			lists.add(index);
		}
	});
	return lists;
}

/** comparisons whose answer PHP 8 changed for a string that is not numeric */
const COMPARISONS = ['<', '>', '<=', '>=', '==', '!=', '<>', '<=>'];

/** tokens that bind looser than a comparison, before its left operand or after its right one */
const LOOSER = [',', ';', '{', '}', '?', ':', '=>', '&&', '||', 'and', 'or', 'xor'];
const BEFORE_OPERAND = ['(', '[', 'T_OPEN_TAG', 'return', 'echo', ...LOOSER, ...ASSIGNMENTS];
const AFTER_OPERAND = [')', ']', 'T_CLOSE_TAG', ...LOOSER];

/** token kinds and keywords that can stand as a name in an operand */
const OPERAND_NAMES = [
	'T_STRING',
	'T_VARIABLE',
	'T_STATIC',
	'T_NAME_QUALIFIED',
	'T_NAME_FULLY_QUALIFIED',
	'T_NAME_RELATIVE',
	'array',
	'isset',
	'empty',
	'static'
];

const JOINS = ['->', '?->', '::'];

/** what PHP's `is_numeric()` accepts in a literal */
function isNumeric(text: string): boolean {
	return /^[ \t\n\r\v\f]*[+-]?(\d+(\.\d*)?([eE][+-]?\d+)?|\.\d+([eE][+-]?\d+)?)[ \t\n\r\v\f]*$/.test(
		text
	);
}

/**
 * wraps the value compared with a number literal in `legacy_number()`; only a variable, a member
 * chain or a call that is the whole of its operand, so no constant expression gains a call
 */
function comparisonSites(
	tokens: PhpToken[],
	before: Map<number, string>,
	after: Map<number, string>
): void {
	const code = (from: number, step: 1 | -1): number => {
		for (let at = from + step; at >= 0 && at < tokens.length; at += step) {
			if (!SKIPPED.includes(tokens[at]!.t)) return at;
		}
		return -1;
	};
	const text = (at: number): string => asciiLower(tokens[at]!.s.trim());
	const is = (at: number, list: readonly string[]): boolean =>
		list.includes(tokens[at]!.t) || list.includes(text(at));
	const isName = (at: number): boolean =>
		OPERAND_NAMES.includes(tokens[at]!.t) || OPERAND_NAMES.includes(text(at));
	const isNumber = (at: number): boolean =>
		at >= 0 && (tokens[at]!.t === 'T_LNUMBER' || tokens[at]!.t === 'T_DNUMBER');
	const match = (from: number, step: 1 | -1, up: string, down: string): number | null => {
		let depth = 0;
		for (let at = from; at >= 0 && at < tokens.length; at += step) {
			if (tokens[at]!.s === up) depth++;
			else if (tokens[at]!.s === down && --depth === 0) return at;
		}
		return null;
	};
	// a string literal that is not numeric
	const isText = (at: number): boolean =>
		tokens[at]!.t === 'T_CONSTANT_ENCAPSED_STRING' && !isNumeric(tokens[at]!.s.slice(1, -1));
	const bounds = (first: number, last: number): boolean => {
		const prev = code(first, -1);
		const next = code(last, 1);
		return (prev < 0 || is(prev, BEFORE_OPERAND)) && (next < 0 || is(next, AFTER_OPERAND));
	};
	const start = (from: number): number | null => {
		let at = from;
		let varies = false;
		for (;;) {
			const token = tokens[at]!.s;
			if (token === ')' || token === ']') {
				const open = match(at, -1, token, token === ')' ? '(' : '[');
				if (open === null) return null;
				const prev = code(open, -1);
				if (
					prev < 0 ||
					!(isName(prev) || tokens[prev]!.s === ')' || tokens[prev]!.s === ']')
				) {
					return varies ? open : null;
				}
				varies ||= token === ')';
				at = prev;
				continue;
			}
			if (!isName(at)) return null;
			varies ||= tokens[at]!.t === 'T_VARIABLE';
			const prev = code(at, -1);
			if (prev < 0 || !JOINS.includes(tokens[prev]!.s)) return varies ? at : null;
			at = code(prev, -1);
			if (at < 0) return null;
		}
	};
	const end = (from: number): number | null => {
		if (!isName(from)) return null;
		let at = from;
		let varies = tokens[at]!.t === 'T_VARIABLE';
		for (;;) {
			const next = code(at, 1);
			const token = next < 0 ? '' : tokens[next]!.s;
			if (token === '(' || token === '[') {
				const close = match(next, 1, token, token === '(' ? ')' : ']');
				if (close === null) return null;
				varies ||= token === '(';
				at = close;
			} else if (JOINS.includes(token)) {
				at = code(next, 1);
				if (at < 0 || !isName(at)) return null;
				varies ||= tokens[at]!.t === 'T_VARIABLE';
			} else {
				return varies ? at : null;
			}
		}
	};
	const wrap = (first: number, last: number): void => {
		before.set(first, `${before.get(first) ?? ''}legacy_number(`);
		after.set(last, `${after.get(last) ?? ''})`);
	};
	tokens.forEach((token, index) => {
		if (!COMPARISONS.includes(token.s)) return;
		const left = code(index, -1);
		const right = code(index, 1);
		if (left < 0 || right < 0) return;
		if (isText(right) || isText(left)) {
			const string = isText(right) ? right : left;
			const first = isText(right) ? start(left) : right;
			const last = isText(right) ? left : end(right);
			if (
				(token.s === '==' || token.s === '!=' || token.s === '<>') &&
				first !== null &&
				last !== null
			) {
				if (bounds(Math.min(first, string), Math.max(last, string))) {
					before.set(first, `${before.get(first) ?? ''}legacy_like(`);
					after.set(last, `${after.get(last) ?? ''}, ${tokens[string]!.s})`);
				}
			}
			return;
		}
		const literalEnd = tokens[right]!.s === '-' ? code(right, 1) : right;
		if (isNumber(literalEnd)) {
			const first = start(left);
			if (first !== null && bounds(first, literalEnd)) wrap(first, left);
			return;
		}
		if (!isNumber(left)) return;
		const sign = code(left, -1);
		const literal = sign >= 0 && tokens[sign]!.s === '-' ? sign : left;
		const last = end(right);
		if (last !== null && bounds(literal, last)) wrap(right, last);
	});
}

type Frame = { start: number | null; open: boolean[]; done: boolean | null; block: boolean };

/**
 * parenthesizes `a ? b : c ? d : e` as `(a ? b : c) ? d : e`, the grouping PHP 7 gave it; a chain
 * of `?:` alone is still allowed and stays
 */
function ternarySites(
	tokens: PhpToken[],
	before: Map<number, string>,
	after: Map<number, string>
): void {
	const fresh = (block: boolean): Frame => ({ start: null, open: [], done: null, block });
	let frame = fresh(false);
	const stack: Frame[] = [];
	let last = -1;
	tokens.forEach((token, index) => {
		if (SKIPPED.includes(token.t)) return;
		const text = asciiLower(token.s.trim());
		const ends = EXPRESSION_STARTS.includes(token.t) || EXPRESSION_STARTS.includes(text);
		if (ends || (frame.open.length === 0 && ASSIGNMENTS.includes(text))) {
			frame = fresh(frame.block);
		} else if (token.s === ')' || token.s === ']' || token.s === '}') {
			const block = frame.block;
			frame = stack.pop() ?? fresh(false);
			if (block) frame = fresh(frame.block);
		} else {
			frame.start ??= index;
			if (token.s === '(' || token.s === '[' || token.s === '#[' || opens(token)) {
				stack.push(frame);
				frame = fresh(token.s === '{' && token.t === '{');
			} else if (
				token.s === '?' &&
				!(last < 0 || BEFORE_TYPE.includes(asciiLower(tokens[last]!.s)))
			) {
				const next = nextNonSpace(tokens, index);
				const short = next >= 0 && tokens[next]?.s === ':';
				if (frame.open.length === 0 && frame.done !== null && !(short && frame.done)) {
					before.set(frame.start!, `${before.get(frame.start!) ?? ''}(`);
					after.set(last, `${after.get(last) ?? ''})`);
				}
				frame.open.push(short);
			} else if (token.s === ':') {
				if (frame.open.length === 0) frame = fresh(frame.block);
				else frame.done = frame.open.pop()!;
			}
		}
		last = index;
	});
}

/**
 * renames a global `__autoload()` and its calls and registers it where it was declared; PHP 8 stops
 * at the declaration even in a branch that never runs
 */
function autoloadSites(tokens: PhpToken[], after: Map<number, string>): Map<number, string> {
	const replace = new Map<number, string>();
	if (tokens.some((token) => kind(token) === 'T_NAMESPACE')) return replace;
	let methods: Set<number> | undefined;
	tokens.forEach((token, index) => {
		if (kind(token) !== 'T_STRING' || asciiLower(token.s) !== '__autoload') return;
		let prev = previousNonSpace(tokens, index);
		if (prev >= 0 && isReferenceOrSpread(tokens[prev]!)) prev = previousNonSpace(tokens, prev);
		const open = nextNonSpace(tokens, index);
		if (open < 0 || tokens[open]?.s !== '(') return;
		if (prev < 0 || kind(tokens[prev]!) !== 'T_FUNCTION') {
			if (isCallName(tokens, index)) replace.set(index, 'legacy_autoload');
			return;
		}
		methods ??= methodParameterLists(tokens);
		if (methods.has(open)) return;
		const brace = tokens.findIndex((found, at) => at > open && found.s === '{');
		const close = brace < 0 ? null : closingBrace(tokens, brace);
		if (close === null) return;
		replace.set(index, 'legacy_autoload');
		after.set(close, `${after.get(close) ?? ''} \\spl_autoload_register('legacy_autoload');`);
	});
	return replace;
}

/** the `&` before a by-reference parameter's variable, or null when it is not by reference */
function referenceMarker(tokens: PhpToken[], variable: number): number | null {
	const amp = previousNonSpace(tokens, variable);
	if (amp < 0 || !isReferenceOrSpread(tokens[amp]!) || kind(tokens[amp]!) === 'T_ELLIPSIS') {
		return null;
	}
	for (let k = amp - 1; k >= 0 && tokens[k]!.t !== '(' && tokens[k]!.t !== ','; k--) {
		if (PROMOTED_KINDS.includes(kind(tokens[k]!))) return null;
	}
	return amp;
}

/** the helper name at each call of a function PHP 8 made fatal on a value PHP 7 accepted */
function legacyCallSites(tokens: PhpToken[], extra: readonly string[]): Map<number, string> {
	const methods = methodParameterLists(tokens);
	const declared = new Set<string>();
	tokens.forEach((token, index) => {
		const name = nextNonSpace(tokens, index);
		if (kind(token) !== 'T_FUNCTION' || name < 0) return;
		const open = nextNonSpace(tokens, name);
		if (kind(tokens[name]!) === 'T_STRING' && open >= 0 && !methods.has(open)) {
			declared.add(asciiLower(tokens[name]!.s));
		}
	});
	const replace = new Map<number, string>();
	tokens.forEach((token, index) => {
		const k = kind(token);
		if (k !== 'T_STRING' && k !== 'T_NAME_FULLY_QUALIFIED') return;
		const short = asciiLower(token.s.replace(/^\\+/, ''));
		const listed =
			LEGACY_CALLS.includes(short) ||
			extra.includes(short) ||
			(short === 'each' && feedsList(tokens, index));
		if (!listed || declared.has(short) || !isCallName(tokens, index)) {
			return;
		}
		const qualifier = k === 'T_NAME_FULLY_QUALIFIED' ? '\\' : '';
		replace.set(index, `${qualifier}legacy_${short}`);
	});
	return replace;
}

/** whether a call is the right side of a list() assignment */
function feedsList(tokens: PhpToken[], index: number): boolean {
	const equals = previousNonSpace(tokens, index);
	if (equals < 0 || tokens[equals]!.t !== '=') return false;
	let depth = 0;
	for (let at = previousNonSpace(tokens, equals); at >= 0; at--) {
		if (tokens[at]!.t === ')') depth++;
		else if (tokens[at]!.t === '(' && --depth === 0) {
			const before = previousNonSpace(tokens, at);
			return before >= 0 && kind(tokens[before]!) === 'T_LIST';
		}
		if (depth === 0) return false;
	}
	return false;
}

/** whether a name token opens a call of a plain function name */
function isCallName(tokens: PhpToken[], index: number): boolean {
	const open = nextNonSpace(tokens, index);
	const prev = previousNonSpace(tokens, index);
	const member = prev >= 0 && NOT_A_CALL.includes(kind(tokens[prev]!));
	return open >= 0 && tokens[open]!.t === '(' && !member;
}

/** the reference marker dropped from each assignment into `$form_state`, with the space after it */
function formStateReferenceSites(tokens: PhpToken[]): Map<number, string> {
	const replace = new Map<number, string>();
	tokens.forEach((token, index) => {
		if (kind(token) !== 'T_VARIABLE' || token.s !== '$form_state') return;
		let k = nextNonSpace(tokens, index);
		if (k < 0 || tokens[k]!.t !== '[') return;
		while (k >= 0 && tokens[k]!.t === '[') {
			const close = closingBracket(tokens, k);
			k = close === null ? -1 : nextNonSpace(tokens, close);
		}
		if (k < 0 || tokens[k]!.s !== '=') return;
		const marker = nextNonSpace(tokens, k);
		if (marker < 0 || !isReferenceOrSpread(tokens[marker]!)) return;
		replace.set(marker, '');
		if (tokens[marker + 1]?.t === 'T_WHITESPACE') replace.set(marker + 1, '');
	});
	return replace;
}

/** the `(string) t` text at each `t()` call used as an array key */
function translatedKeySites(tokens: PhpToken[]): Map<number, string> {
	const replace = new Map<number, string>();
	tokens.forEach((token, index) => {
		if (
			kind(token) !== 'T_STRING' ||
			asciiLower(token.s) !== 't' ||
			!isCallName(tokens, index)
		) {
			return;
		}
		const close = closingBracket(tokens, nextNonSpace(tokens, index));
		if (close === null) return;
		const after = nextNonSpace(tokens, close);
		const bracket = previousNonSpace(tokens, index);
		const base = bracket >= 0 ? previousNonSpace(tokens, bracket) : -1;
		const key = after >= 0 && tokens[after]!.s === '=>';
		const dimension =
			bracket >= 0 &&
			tokens[bracket]!.t === '[' &&
			after >= 0 &&
			tokens[after]!.t === ']' &&
			base >= 0 &&
			(kind(tokens[base]!) === 'T_VARIABLE' ||
				tokens[base]!.t === ']' ||
				tokens[base]!.t === ')');
		if (key || dimension) replace.set(index, `(string) ${token.s}`);
	});
	return replace;
}

/** the bracket that closes the one at an index, or null when the list ends first */
function closingBracket(tokens: PhpToken[], open: number): number | null {
	let depth = 0;
	for (let k = open; k < tokens.length; k++) {
		const token = tokens[k]!;
		if (token.t === '(' || token.t === '[' || opens(token)) {
			depth++;
		} else if (token.t === ')' || token.t === ']' || token.t === '}') {
			depth--;
			if (depth === 0) return k;
		}
	}
	return null;
}

/** the text before and after the argument array of each call_user_func_array() */
function positionalSites(tokens: PhpToken[]): [Map<number, string>, Map<number, string>] {
	const before = new Map<number, string>();
	const after = new Map<number, string>();
	tokens.forEach((token, index) => {
		if (
			kind(token) !== 'T_STRING' ||
			asciiLower(token.s) !== 'call_user_func_array' ||
			!isCallName(tokens, index)
		) {
			return;
		}
		const span = secondArgument(tokens, nextNonSpace(tokens, index));
		if (span === null) return;
		const [first, last] = span;
		const colon = nextNonSpace(tokens, first);
		const named = kind(tokens[first]!) === 'T_STRING' && colon >= 0 && tokens[colon]!.t === ':';
		if (named || kind(tokens[first]!) === 'T_ELLIPSIS') return;
		before.set(first, 'legacy_positional(');
		after.set(last, ')');
	});
	return [before, after];
}

/** the first and last significant token of the second argument of a call, or null */
function secondArgument(tokens: PhpToken[], open: number): [number, number] | null {
	let depth = 0;
	const commas: number[] = [];
	let close = -1;
	for (let k = open + 1; k < tokens.length; k++) {
		const token = tokens[k]!;
		if (depth === 0 && token.t === ')') {
			close = k;
			break;
		}
		if (depth === 0 && token.t === ',') {
			commas.push(k);
		} else if (token.t === '(' || token.t === '[' || opens(token)) {
			depth++;
		} else if (token.t === ')' || token.t === ']' || token.t === '}') {
			depth--;
		}
	}
	if (close < 0 || commas.length !== 1) return null;
	let first = -1;
	let last = -1;
	for (let k = commas[0]! + 1; k < close; k++) {
		if (SKIPPED.includes(tokens[k]!.t)) continue;
		if (first < 0) first = k;
		last = k;
	}
	return first < 0 ? null : [first, last];
}

/** whether a `{` at an index follows something that takes a curly offset */
function startsOffset(tokens: PhpToken[], open: number, replace: Map<number, string>): boolean {
	const prev = previousNonSpace(tokens, open);
	if (prev < 0) return false;
	if (tokens[prev]!.t === '}') return replace.get(prev) === ']';
	return isOffsetHead(tokens, prev);
}

/** whether a token can take a curly offset: a variable, a bracket, or a property after an arrow */
function isOffsetHead(tokens: PhpToken[], index: number): boolean {
	const token = tokens[index]!;
	if (token.t === ']') return true;
	const k = kind(token);
	return k === 'T_VARIABLE' || (k === 'T_STRING' && followsArrow(tokens, index));
}

function followsArrow(tokens: PhpToken[], index: number): boolean {
	const prev = previousNonSpace(tokens, index);
	return prev >= 0 && OFFSET_ARROWS.includes(kind(tokens[prev]!));
}

/** the index of the brace that closes the one at an index, or null */
function closingBrace(tokens: PhpToken[], open: number): number | null {
	let depth = 0;
	for (let k = open; k < tokens.length; k++) {
		const token = tokens[k]!;
		if (opens(token)) {
			depth++;
		} else if (token.t === '}') {
			depth--;
			if (depth === 0) return k;
		}
	}
	return null;
}

/** whether the tokens between two braces read as an offset expression */
function isExpression(tokens: PhpToken[], start: number, end: number): boolean {
	let depth = 0;
	for (let k = start; k < end; k++) {
		const token = tokens[k]!;
		if (depth === 0 && token.t === ';') return false;
		if (depth === 0 && token.t === '{') {
			const prev = previousNonSpace(tokens, k);
			if (prev < 0 || (tokens[prev]!.t !== '}' && !isOffsetHead(tokens, prev))) return false;
		}
		if (opens(token)) {
			depth++;
		} else if (token.t === '}') {
			depth--;
		}
	}
	return previousNonSpace(tokens, end) >= start;
}

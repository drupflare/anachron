/**
 * Rewrites the forms PHP 8.0 to 8.5 deprecate, so legacy code compiles without a message.
 *
 * This is the delivery-time form of the PHP `DeprecationRewriter`: an implicit nullable parameter
 * type, an optional parameter before a required one, `${name}` in a string, a semicolon after `case`
 * or `default`, a non-canonical cast, and (as an option) a class that has no
 * `AllowDynamicProperties` attribute. Every rewrite reads tokens only and keeps each token on its
 * own line. A form it cannot prove safe stays as written and goes to the refusal list. The PHP class
 * is the reference; `tests/ts/deprecations.test.ts` holds this port to its output byte for byte.
 *
 * @module
 */
import { type PhpToken, tokenize } from './php-tokens.js';

/** one form that was left as written, with the line it is on and why */
export type DeprecationRefused = { line: number; reason: string };

/** `allowDynamicProperties` (default true) adds `#[\AllowDynamicProperties]` to classes */
export type DeprecationOptions = { allowDynamicProperties?: boolean };

/** the rewritten source and the forms that stayed */
export type DeprecationResult = { code: string; refused: DeprecationRefused[] };

type Edit = {
	replace: Map<number, string>;
	before: Map<number, string>;
	after: Map<number, string>;
};

type Param = {
	variable: number;
	eq: number | null;
	end: number;
	variadic: boolean;
	typed: boolean;
	typeOk: boolean;
	type: number[];
};

const BLANK = new Set(['T_WHITESPACE', 'T_COMMENT', 'T_DOC_COMMENT']);
const NAME_TOKENS = new Set([
	'T_STRING',
	'T_NAME_QUALIFIED',
	'T_NAME_FULLY_QUALIFIED',
	'T_NAME_RELATIVE',
	'T_ARRAY'
]);
const MODIFIERS = new Set(['T_PUBLIC', 'T_PROTECTED', 'T_PRIVATE', 'T_FINAL']);
const OPENERS = new Set([
	'(',
	'[',
	'{',
	'T_CURLY_OPEN',
	'T_DOLLAR_OPEN_CURLY_BRACES',
	'T_ATTRIBUTE'
]);
const CLOSERS = new Set([')', ']', '}']);
const STRING_BRACES = new Set(['T_CURLY_OPEN', 'T_DOLLAR_OPEN_CURLY_BRACES']);
const MEMBER_ACCESS = new Set([
	'T_DOUBLE_COLON',
	'T_OBJECT_OPERATOR',
	'T_NULLSAFE_OBJECT_OPERATOR'
]);
const LABEL_PREDECESSORS = new Set([
	';',
	':',
	'{',
	'}',
	'T_OPEN_TAG',
	'T_CLOSE_TAG',
	'T_INLINE_HTML'
]);
const CASTS: Record<string, string> = {
	boolean: '(bool)',
	integer: '(int)',
	double: '(float)',
	binary: '(string)'
};
const BAD_CHARACTERS = new Set([
	0, 1, 2, 3, 4, 5, 6, 7, 8, 11, 12, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28,
	29, 30, 31, 127
]);

/** strtolower as PHP does it: ASCII only */
const lower = (s: string): string => s.replace(/[A-Z]/g, (c) => c.toLowerCase());

/** the line breaks the PHP scanner counts: `\n`, `\r\n` and a lone `\r` */
const newlines = (text: string): number => (text.match(/\r\n|\r|\n/g) ?? []).length;

const isBlank = (token: PhpToken): boolean => BLANK.has(token.t);

/** a reserved word, which this tokenizer gives the kind `T_KW` */
const isKeyword = (token: PhpToken, word: string): boolean =>
	token.t === 'T_KW' && lower(token.s) === word;

/** PHP hands back a one character token as a bare string and every other token as an array */
const isArrayToken = (token: PhpToken): boolean => token.t.length > 1;

const isOpener = (token: PhpToken): boolean => OPENERS.has(token.t);

const isReadonly = (token: PhpToken): boolean => isKeyword(token, 'readonly');

function nextNonBlank(tokens: PhpToken[], index: number): number {
	for (let k = index + 1; k < tokens.length; k++) {
		if (!isBlank(tokens[k] as PhpToken)) return k;
	}
	return -1;
}

function previousNonBlank(tokens: PhpToken[], index: number): number {
	for (let k = index - 1; k >= 0; k--) {
		if (!isBlank(tokens[k] as PhpToken)) return k;
	}
	return -1;
}

function matchingParen(tokens: PhpToken[], open: number): number | null {
	let depth = 0;
	for (let k = open; k < tokens.length; k++) {
		const t = (tokens[k] as PhpToken).t;
		if (t === '(') depth++;
		else if (t === ')' && --depth === 0) return k;
	}
	return null;
}

/** whether the ampersand at `index` marks a reference and not an intersection type */
function isReference(tokens: PhpToken[], index: number): boolean {
	const next = nextNonBlank(tokens, index);
	if (next < 0) return false;
	const token = tokens[next] as PhpToken;
	return token.t === 'T_VARIABLE' || token.s === '...';
}

function isTypeToken(token: PhpToken): boolean {
	return (
		NAME_TOKENS.has(token.t) ||
		isKeyword(token, 'callable') ||
		token.t === 'T_AMPERSAND' ||
		token.t === '?' ||
		token.t === '|'
	);
}

/** the index of `__halt_compiler`, after which the file holds data and not code */
function haltIndex(tokens: PhpToken[]): number {
	const at = tokens.findIndex((token) => isKeyword(token, '__halt_compiler'));
	return at < 0 ? tokens.length : at;
}

/** whether a quoted string token has its closing quote as its last character */
function isTerminated(text: string): boolean {
	const bin = /^[bB]/.test(text) ? 1 : 0;
	const quote = text[bin];
	for (let k = bin + 1; k < text.length;) {
		if (text[k] === '\\') k += 2;
		else if (text[k] === quote) return k === text.length - 1;
		else k++;
	}
	return false;
}

/** the first line where the tokens show the source did not tokenize cleanly, or null */
function untidyLine(tokens: PhpToken[], limit: number): number | null {
	const stack: { kind: string; line: number; depth: number }[] = [];
	for (let i = 0; i < limit; i++) {
		const token = tokens[i] as PhpToken;
		const top = stack[stack.length - 1];
		if (token.t === '"' || token.t === '`') {
			if (top !== undefined && top.kind === token.t) stack.pop();
			else stack.push({ kind: token.t, line: token.line, depth: 0 });
		} else if (token.t === '{' && top?.kind === 'C') {
			top.depth++;
		} else if (token.t === '}' && top?.kind === 'C') {
			if (--top.depth === 0) stack.pop();
		} else if (token.t.length === 1 && BAD_CHARACTERS.has(token.t.charCodeAt(0))) {
			return token.line;
		} else if (
			(token.t === 'T_COMMENT' || token.t === 'T_DOC_COMMENT') &&
			token.s.startsWith('/*') &&
			(token.s.length < 4 || !token.s.endsWith('*/'))
		) {
			return token.line;
		} else if (token.t === 'T_CONSTANT_ENCAPSED_STRING' && !isTerminated(token.s)) {
			return token.line;
		} else if (token.t === 'T_START_HEREDOC') {
			stack.push({ kind: 'H', line: token.line, depth: 0 });
		} else if (token.t === 'T_END_HEREDOC') {
			stack.pop();
		} else if (STRING_BRACES.has(token.t)) {
			stack.push({ kind: 'C', line: token.line, depth: 1 });
		} else if (
			token.t === 'T_ENCAPSED_AND_WHITESPACE' &&
			(top === undefined || top.kind === 'C')
		) {
			return token.line;
		}
	}
	return stack.length === 0 ? null : (stack[0] as { line: number }).line;
}

/** the parenthesis of the parameter list a `function` or `fn` keyword starts, or null */
function parameterList(tokens: PhpToken[], index: number): number | null {
	const token = tokens[index] as PhpToken;
	const isFunction = token.t === 'T_FUNCTION';
	if (!isFunction && !isKeyword(token, 'fn')) return null;
	const prev = previousNonBlank(tokens, index);
	if (prev >= 0 && MEMBER_ACCESS.has((tokens[prev] as PhpToken).t)) return null;
	let next = nextNonBlank(tokens, index);
	if (next >= 0 && (tokens[next] as PhpToken).t === 'T_AMPERSAND') {
		next = nextNonBlank(tokens, next);
	}
	if (next < 0) return null;
	if ((tokens[next] as PhpToken).t === '(') return next;
	if (!isFunction || !isArrayToken(tokens[next] as PhpToken)) return null;
	const open = nextNonBlank(tokens, next);
	return open >= 0 && (tokens[open] as PhpToken).t === '(' ? open : null;
}

/** the parts of one parameter from the tokens in `[from, to)`: null for an empty slot, false when unreadable */
function readParameter(tokens: PhpToken[], from: number, to: number): Param | false | null {
	let variable: number | null = null;
	let eq: number | null = null;
	let end: number | null = null;
	let variadic = false;
	let typed = false;
	let typeOk = true;
	const type: number[] = [];
	let depth = 0;
	for (let k = from; k < to; k++) {
		const token = tokens[k] as PhpToken;
		if (isBlank(token)) continue;
		end = k;
		if (isOpener(token)) {
			if (depth === 0 && variable === null && token.t === '(') {
				typed = true;
				typeOk = false;
			}
			depth++;
		} else if (CLOSERS.has(token.t)) {
			depth--;
		} else if (depth > 0) {
			continue;
		} else if (variable !== null) {
			if (token.t === '=' && eq === null) eq = k;
		} else if (token.t === 'T_VARIABLE') {
			variable = k;
		} else if (token.s === '...') {
			variadic = true;
		} else if (
			(token.t === 'T_AMPERSAND' && isReference(tokens, k)) ||
			MODIFIERS.has(token.t) ||
			isReadonly(token)
		) {
			continue;
		} else {
			typed = true;
			if (isTypeToken(token)) type.push(k);
			else typeOk = false;
		}
	}
	if (end === null) return null;
	if (variable === null) return false;
	return { variable, eq, end, variadic, typed, typeOk, type };
}

/** gives a typed parameter whose default is null a nullable type; true when it accepts null afterwards */
function makeNullable(
	tokens: PhpToken[],
	param: Param,
	edit: Edit,
	refused: DeprecationRefused[]
): boolean {
	if (!param.typeOk || param.type.length === 0) return false;
	const type = param.type;
	const names: string[] = [];
	let union = false;
	let intersection = false;
	for (const at of type) {
		const token = tokens[at] as PhpToken;
		if (token.t === '|') union = true;
		else if (token.t === 'T_AMPERSAND') intersection = true;
		else if (token.t !== '?') names.push(lower(token.s.replace(/^\\+/, '')));
	}
	if (
		(tokens[type[0] as number] as PhpToken).t === '?' ||
		names.includes('null') ||
		(names.length === 1 && names[0] === 'mixed')
	) {
		return true;
	}
	if (union && !intersection) {
		edit.after.set(type[type.length - 1] as number, '|null');
		return true;
	}
	if (intersection && !union) {
		refused.push({
			line: (tokens[param.variable] as PhpToken).line,
			reason: 'an intersection type cannot be made nullable'
		});
		return false;
	}
	if (type.length === 1) {
		edit.before.set(type[0] as number, '?');
		return true;
	}
	return false;
}

/** whether the default of a parameter is the constant null and nothing else */
function isNullDefault(tokens: PhpToken[], eq: number, end: number): boolean {
	const value = nextNonBlank(tokens, eq);
	const token = tokens[value];
	return (
		value === end && token !== undefined && token.t === 'T_STRING' && lower(token.s) === 'null'
	);
}

/** removes a default and the whitespace before the equals sign, keeping the line breaks */
function dropDefault(tokens: PhpToken[], eq: number, end: number, edit: Edit): void {
	const before = tokens[eq - 1] as PhpToken;
	const start = before.t === 'T_WHITESPACE' ? eq - 1 : eq;
	for (let k = start; k <= end; k++) {
		edit.replace.set(k, '\n'.repeat(newlines((tokens[k] as PhpToken).s)));
	}
}

function parameters(
	tokens: PhpToken[],
	open: number,
	close: number,
	edit: Edit,
	refused: DeprecationRefused[]
): void {
	const params: Param[] = [];
	let start = open + 1;
	let depth = 0;
	for (let k = open + 1; k <= close; k++) {
		const token = tokens[k] as PhpToken;
		if (k === close || (depth === 0 && token.t === ',')) {
			const param = readParameter(tokens, start, k);
			if (param === false) return;
			if (param !== null) params.push(param);
			start = k + 1;
		} else if (isOpener(token)) {
			depth++;
		} else if (CLOSERS.has(token.t)) {
			depth--;
		}
	}

	const requiredAfter: boolean[] = [];
	let seen = false;
	for (let n = params.length - 1; n >= 0; n--) {
		const param = params[n] as Param;
		requiredAfter[n] = seen;
		seen = seen || (param.eq === null && !param.variadic);
	}
	for (const [n, param] of params.entries()) {
		if (param.eq === null) continue;
		let safe = true;
		if (isNullDefault(tokens, param.eq, param.end) && param.typed) {
			safe = makeNullable(tokens, param, edit, refused);
		}
		if (requiredAfter[n] && safe) dropDefault(tokens, param.eq, param.end, edit);
	}
}

function parameterSites(
	tokens: PhpToken[],
	limit: number,
	edit: Edit,
	refused: DeprecationRefused[]
): void {
	for (let i = 0; i < limit; i++) {
		const open = parameterList(tokens, i);
		const close = open === null ? null : matchingParen(tokens, open);
		if (open !== null && close !== null) parameters(tokens, open, close, edit, refused);
	}
}

function interpolationSites(
	tokens: PhpToken[],
	limit: number,
	edit: Edit,
	refused: DeprecationRefused[]
): void {
	for (let i = 0; i < limit; i++) {
		const token = tokens[i] as PhpToken;
		if (token.t !== 'T_DOLLAR_OPEN_CURLY_BRACES') continue;
		if (tokens[i + 1]?.t === 'T_STRING_VARNAME') {
			edit.replace.set(i, '{$');
		} else {
			refused.push({
				line: token.line,
				reason: 'a variable name given by an expression in a string'
			});
		}
	}
}

/** the semicolon that ends a `case` label, or null when it already ends in a colon */
function caseEnd(
	tokens: PhpToken[],
	index: number,
	limit: number,
	line: number,
	refused: DeprecationRefused[]
): number | null {
	let depth = 0;
	let ternary = 0;
	for (let k = index + 1; k < limit; k++) {
		const token = tokens[k] as PhpToken;
		if (isOpener(token)) {
			depth++;
		} else if (CLOSERS.has(token.t)) {
			if (depth === 0) break;
			depth--;
		} else if (depth > 0) {
			continue;
		} else if (token.t === '?') {
			ternary++;
		} else if (token.t === ':') {
			if (ternary === 0) return null;
			ternary--;
		} else if (token.t === ';') {
			return k;
		} else if (token.t === 'T_CLOSE_TAG') {
			break;
		}
	}
	refused.push({ line, reason: 'a case label whose end was not found' });
	return null;
}

function labelSites(
	tokens: PhpToken[],
	limit: number,
	edit: Edit,
	refused: DeprecationRefused[]
): void {
	const frames: string[] = [];
	let enumPending = false;
	for (let i = 0; i < limit; i++) {
		const token = tokens[i] as PhpToken;
		if (token.t === '{') {
			frames.push(enumPending ? 'enum' : 'other');
			enumPending = false;
		} else if (STRING_BRACES.has(token.t)) {
			frames.push('other');
		} else if (token.t === '}') {
			frames.pop();
		} else if (token.t === 'T_ENUM') {
			enumPending = true;
		} else if (isKeyword(token, 'case') || isKeyword(token, 'default')) {
			if (frames[frames.length - 1] === 'enum') continue;
			const prev = previousNonBlank(tokens, i);
			if (prev < 0 || !LABEL_PREDECESSORS.has((tokens[prev] as PhpToken).t)) continue;
			let semicolon: number | null;
			if (isKeyword(token, 'default')) {
				const next = nextNonBlank(tokens, i);
				semicolon = next >= 0 && (tokens[next] as PhpToken).t === ';' ? next : null;
			} else {
				semicolon = caseEnd(tokens, i, limit, token.line, refused);
			}
			if (semicolon !== null) edit.replace.set(semicolon, ':');
		}
	}
}

function castSites(tokens: PhpToken[], limit: number, edit: Edit): void {
	for (let i = 0; i < limit; i++) {
		const token = tokens[i] as PhpToken;
		if (token.t !== 'T_CAST') continue;
		const name = lower(token.s.slice(1, -1).trim());
		const canonical = CASTS[name];
		if (canonical !== undefined) edit.replace.set(i, canonical);
	}
}

/** whether the attribute groups that end at `at` include `AllowDynamicProperties`, or cannot be read */
function hasAllowAttribute(tokens: PhpToken[], start: number): boolean {
	let at = start;
	while (at >= 0 && (tokens[at] as PhpToken).t === ']') {
		let depth = 0;
		let group: number | null = null;
		for (let k = at; k >= 0; k--) {
			const t = (tokens[k] as PhpToken).t;
			if (t === ']') {
				depth++;
			} else if (t === '[' || t === 'T_ATTRIBUTE') {
				depth--;
				if (depth === 0) {
					group = t === 'T_ATTRIBUTE' ? k : null;
					break;
				}
			}
		}
		if (group === null) return true;
		let level = 0;
		for (let k = group; k <= at; k++) {
			const token = tokens[k] as PhpToken;
			if (isOpener(token)) {
				level++;
			} else if (CLOSERS.has(token.t)) {
				level--;
			} else if (level === 1) {
				const prev = tokens[previousNonBlank(tokens, k)] as PhpToken;
				const head = prev.t === ',' || prev.t === 'T_ATTRIBUTE';
				if (head && lower(token.s.replace(/^\\+/, '')) === 'allowdynamicproperties')
					return true;
			}
		}
		at = previousNonBlank(tokens, group);
	}
	return false;
}

/** methods for which PHP's own interfaces declare a return type, by lowercase name */
const TENTATIVE = [
	'offsetexists',
	'offsetget',
	'offsetset',
	'offsetunset',
	'current',
	'key',
	'next',
	'rewind',
	'valid',
	'count',
	'getiterator',
	'jsonserialize'
];

/** marks a method PHP gives a return type to, when a subclass or implementation declares none */
function returnTypeSites(tokens: PhpToken[], limit: number, edit: Edit): void {
	let depth = 0;
	const classes: number[] = [];
	let head = false;
	for (let i = 0; i < limit; i++) {
		const token = tokens[i] as PhpToken;
		if (token.t === 'T_EXTENDS' || token.t === 'T_IMPLEMENTS') {
			head = true;
		} else if (['{', 'T_CURLY_OPEN', 'T_DOLLAR_OPEN_CURLY_BRACES'].includes(token.t)) {
			depth++;
			if (head) {
				classes.push(depth);
				head = false;
			}
		} else if (token.s === '}' && token.t === '}') {
			if (classes.at(-1) === depth) classes.pop();
			depth--;
		} else if (token.t === 'T_FUNCTION' && classes.at(-1) === depth) {
			const start = untypedMethod(tokens, i);
			if (start !== null) edit.before.set(start, '#[\\ReturnTypeWillChange] ');
		}
	}
}

/** where a method that needs the attribute starts, or null when it does not need it */
function untypedMethod(tokens: PhpToken[], at: number): number | null {
	let name = nextNonBlank(tokens, at);
	if (name >= 0 && tokens[name]?.s === '&') name = nextNonBlank(tokens, name);
	if (name < 0 || !TENTATIVE.includes((tokens[name] as PhpToken).s.toLowerCase())) return null;
	let depth = 0;
	let close = nextNonBlank(tokens, name);
	for (; close >= 0 && close < tokens.length; close++) {
		if (tokens[close]?.s === '(') depth++;
		else if (tokens[close]?.s === ')' && --depth === 0) break;
	}
	const after = nextNonBlank(tokens, close);
	if (after >= 0 && tokens[after]?.s === ':') return null;
	let start = at;
	for (let i = previousNonBlank(tokens, at); i >= 0; i = previousNonBlank(tokens, i)) {
		const token = tokens[i] as PhpToken;
		if (token.s === ';' || token.s === '{' || token.s === '}') break;
		if (token.s.includes('ReturnTypeWillChange')) return null;
		if (token.t === 'T_OPEN_TAG') break;
		if (/^(public|protected|private|static|final|abstract)$/i.test(token.s)) start = i;
	}
	return start;
}

/**
 * gives a class that implements `Serializable` the two methods PHP 8.1 asks for, on the line of its
 * closing brace
 */
function serializableSites(tokens: PhpToken[], limit: number, edit: Edit): void {
	for (let i = 0; i < limit; i++) {
		if (tokens[i]?.t !== 'T_IMPLEMENTS') continue;
		let named = false;
		let k = i + 1;
		for (; k < limit && tokens[k]?.s !== '{'; k++) {
			named = named || (tokens[k] as PhpToken).s.replace(/^\\+/, '') === 'Serializable';
		}
		if (!named) continue;
		let depth = 0;
		let close = k;
		let has = false;
		for (; close < limit; close++) {
			const token = tokens[close] as PhpToken;
			if (['{', 'T_CURLY_OPEN', 'T_DOLLAR_OPEN_CURLY_BRACES'].includes(token.t)) depth++;
			else if (token.t === '}' && --depth === 0) break;
			else if (token.s.toLowerCase() === '__serialize') has = true;
		}
		if (has || close >= limit) continue;
		edit.before.set(
			close,
			'public function __serialize(): array { return [$this->serialize()]; } ' +
				'public function __unserialize(array $data): void { $this->unserialize($data[0]); } ' +
				(edit.before.get(close) ?? '')
		);
	}
}

/** drops `final` from a private method other than a constructor, which PHP 8 reports */
function privateFinalSites(tokens: PhpToken[], limit: number, edit: Edit): void {
	for (let i = 0; i < limit; i++) {
		if (tokens[i]?.t !== 'T_FINAL') continue;
		const before = previousNonBlank(tokens, i);
		let isPrivate = before >= 0 && tokens[before]?.t === 'T_PRIVATE';
		let at = nextNonBlank(tokens, i);
		while (at >= 0 && (tokens[at]?.t === 'T_PRIVATE' || tokens[at]?.t === 'T_STATIC')) {
			isPrivate = isPrivate || tokens[at]?.t === 'T_PRIVATE';
			at = nextNonBlank(tokens, at);
		}
		if (!isPrivate || at < 0 || tokens[at]?.t !== 'T_FUNCTION') continue;
		const name = nextNonBlank(tokens, at);
		if (name >= 0 && tokens[name]?.s.toLowerCase() !== '__construct') edit.replace.set(i, '');
	}
}

const BRACES = ['{', 'T_CURLY_OPEN', 'T_DOLLAR_OPEN_CURLY_BRACES'];

/**
 * gives a class whose constructor is named after it a `__construct()` that calls it, which PHP 8
 * needs to fill the object
 */
function namedConstructorSites(tokens: PhpToken[], limit: number, edit: Edit): void {
	for (let i = 0; i < limit; i++) {
		if (tokens[i]?.t !== 'T_CLASS') continue;
		const at = nextNonBlank(tokens, i);
		if (at < 0 || tokens[at]?.t !== 'T_STRING') continue;
		const own = tokens[at]!.s.toLowerCase();
		let depth = 0;
		let found = -1;
		let modern = false;
		let k = at;
		for (; k < limit; k++) {
			const token = tokens[k]!;
			if (BRACES.includes(token.t)) depth++;
			else if (token.t === '}') {
				if (--depth === 0) break;
			} else if (depth === 1 && token.t === 'T_FUNCTION') {
				let name = nextNonBlank(tokens, k);
				if (name >= 0 && tokens[name]?.s === '&') name = nextNonBlank(tokens, name);
				const lower = name < 0 ? '' : tokens[name]!.s.toLowerCase();
				modern ||= lower === '__construct';
				if (lower === own) found = name;
			}
		}
		if (found >= 0 && !modern && k < limit) {
			edit.before.set(k, constructorFor(tokens, found) + (edit.before.get(k) ?? ''));
		}
	}
}

/** the `__construct()` that calls a constructor named after its class */
function constructorFor(tokens: PhpToken[], name: number): string {
	const method = tokens[name]!.s;
	let depth = 0;
	let list = '';
	const variables: string[] = [];
	let byReference = false;
	for (let i = nextNonBlank(tokens, name); i >= 0 && i < tokens.length; i++) {
		const token = tokens[i]!;
		if (token.s === '(' && ++depth === 1) continue;
		if (token.s === ')' && --depth === 0) break;
		if (token.t === 'T_COMMENT' || token.t === 'T_DOC_COMMENT') continue;
		byReference ||= token.s === '&';
		if (token.t === 'T_VARIABLE') variables.push(token.s);
		list += token.t === 'T_WHITESPACE' ? ' ' : token.s;
	}
	return byReference
		? `public function __construct(${list.trim()}) { $this->${method}(${variables.join(', ')}); } `
		: `public function __construct() { call_user_func_array(array($this, '${method}'), func_get_args()); } `;
}

/**
 * reads an unquoted word used as a key, `$row[name]`, as PHP 7 did: the constant if one exists and
 * the word otherwise; capitals are left alone, as is the form inside a string
 */
function barewordSites(tokens: PhpToken[], limit: number, edit: Edit): void {
	const quoted = [false];
	for (let i = 0; i < limit; i++) {
		const token = tokens[i]!;
		if (token.t === '"') {
			quoted[quoted.length - 1] = !quoted[quoted.length - 1];
			continue;
		}
		if (token.t === 'T_START_HEREDOC' || token.t === 'T_END_HEREDOC') {
			quoted[quoted.length - 1] = token.t === 'T_START_HEREDOC';
			continue;
		}
		if (BRACES.includes(token.t)) {
			quoted.push(false);
			continue;
		}
		if (token.t === '}' && quoted.length > 1) {
			quoted.pop();
			continue;
		}
		if (token.t !== '[' || quoted[quoted.length - 1]) continue;
		const prev = previousNonBlank(tokens, i);
		const word = nextNonBlank(tokens, i);
		const close = word < 0 ? -1 : nextNonBlank(tokens, word);
		if (prev < 0 || close < 0 || tokens[close]?.t !== ']') continue;
		const key = tokens[word]!;
		if (key.t !== 'T_STRING' || !/[a-z]/.test(key.s)) continue;
		if (['true', 'false', 'null'].includes(key.s.toLowerCase())) continue;
		const before = tokens[prev]!;
		const arrow = previousNonBlank(tokens, prev);
		const property =
			before.t === 'T_STRING' && arrow >= 0 && tokens[arrow]?.t === 'T_OBJECT_OPERATOR';
		if (before.t !== ']' && before.t !== 'T_VARIABLE' && !property) continue;
		edit.replace.set(word, `(defined('${key.s}') ? constant('${key.s}') : '${key.s}')`);
	}
}

function classSites(
	tokens: PhpToken[],
	limit: number,
	edit: Edit,
	refused: DeprecationRefused[]
): void {
	for (let i = 0; i < limit; i++) {
		const token = tokens[i] as PhpToken;
		if (token.t !== 'T_CLASS') continue;
		const prev = previousNonBlank(tokens, i);
		if (prev >= 0 && (tokens[prev] as PhpToken).t === 'T_DOUBLE_COLON') continue;
		let start = i;
		let readonly = false;
		let before = prev;
		while (before >= 0) {
			const mod = tokens[before] as PhpToken;
			if (mod.t !== 'T_FINAL' && mod.t !== 'T_ABSTRACT' && !isReadonly(mod)) break;
			readonly = readonly || isReadonly(mod);
			start = before;
			before = previousNonBlank(tokens, before);
		}
		const anonymous = before >= 0 && (tokens[before] as PhpToken).t === 'T_NEW';
		const next = nextNonBlank(tokens, i);
		const named = next >= 0 && (tokens[next] as PhpToken).t === 'T_STRING';
		if (!anonymous && !named) continue;
		if (readonly) {
			refused.push({
				line: token.line,
				reason: 'a readonly class cannot take the AllowDynamicProperties attribute'
			});
			continue;
		}
		if (!anonymous && hasAllowAttribute(tokens, before)) continue;
		edit.before.set(start, '#[\\AllowDynamicProperties] ');
	}
}

/**
 * Rewrites every deprecated form in a source.
 *
 * The answer holds the rewritten code, which is the input string itself when there is nothing to
 * rewrite or the source does not tokenize cleanly, and a `refused` row for each form left as
 * written, in the order the PHP class reports them.
 */
export function rewriteDeprecations(
	code: string,
	options: DeprecationOptions = {}
): DeprecationResult {
	const tokens = tokenize(code);
	const limit = haltIndex(tokens);
	const refused: DeprecationRefused[] = [];
	const bad = untidyLine(tokens, limit);
	if (bad !== null) {
		refused.push({ line: bad, reason: 'the file does not tokenize cleanly' });
		return { code, refused };
	}

	const edit: Edit = { replace: new Map(), before: new Map(), after: new Map() };
	parameterSites(tokens, limit, edit, refused);
	returnTypeSites(tokens, limit, edit);
	serializableSites(tokens, limit, edit);
	privateFinalSites(tokens, limit, edit);
	if (!tokens.slice(0, limit).some((token) => token.t === 'T_NAMESPACE')) {
		namedConstructorSites(tokens, limit, edit);
		barewordSites(tokens, limit, edit);
	}
	interpolationSites(tokens, limit, edit, refused);
	labelSites(tokens, limit, edit, refused);
	castSites(tokens, limit, edit);
	if (options.allowDynamicProperties ?? true) classSites(tokens, limit, edit, refused);
	if (edit.replace.size === 0 && edit.before.size === 0 && edit.after.size === 0) {
		return { code, refused };
	}

	const out = tokens.map(
		(token, index) =>
			(edit.before.get(index) ?? '') +
			(edit.replace.get(index) ?? token.s) +
			(edit.after.get(index) ?? '')
	);
	return { code: out.join(''), refused };
}

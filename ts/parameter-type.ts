/**
 * Drops the type of a method parameter that a parent in the same tree leaves untyped.
 *
 * This is the TypeScript form of the PHP `ParameterTypeRewriter`. PHP 8 makes a child that narrows
 * an untyped parent parameter a fatal error, so the child loses its type and keeps its default.
 * A tree is indexed first (`parameterTypeIndex`), then each source is rewritten against that index.
 * The rewrite removes tokens only, and a type spanning a line break keeps its line break, so the
 * line count holds. `tests/ts/parameter-type.test.ts` holds this port to the PHP class byte for byte.
 *
 * @module
 */
import { type PhpToken, tokenize } from './php-tokens.js';

/** one method's parameters: whether each has a type, and the token indexes that drop it */
type Param = { typed: boolean; remove: number[] };
type Method = { name: string; private: boolean; params: Param[] };
type Declaration = { fqn: string; parents: string[]; open: number; close: number };

/** the declarations of a tree, keyed by fully qualified name */
export type ParameterIndex = Map<string, { parents: string[]; methods: Map<string, boolean[]> }>;

const NAME_TOKENS = new Set([
	'T_STRING',
	'T_NAME_QUALIFIED',
	'T_NAME_FULLY_QUALIFIED',
	'T_NAME_RELATIVE'
]);
const SPACE = new Set(['T_WHITESPACE', 'T_COMMENT', 'T_DOC_COMMENT']);
const MODIFIERS = new Set([
	...SPACE,
	'T_PUBLIC',
	'T_PROTECTED',
	'T_STATIC',
	'T_ABSTRACT',
	'T_FINAL'
]);
const VISIBILITY = new Set(['T_PUBLIC', 'T_PROTECTED', 'T_PRIVATE']);

// PHP lowercases with ASCII rules only (since 8.2), so `toLowerCase` would differ on non-ASCII names
const asciiLower = (text: string): string => text.replace(/[A-Z]/g, (c) => c.toLowerCase());
const ltrim = (text: string): string => text.replace(/^\\+/, '');
// token_get_all gives a single character as a string, so only multi-character tokens are arrays
const isArray = (tok: PhpToken): boolean => tok.t.startsWith('T_') || tok.t === 'op';
const isEllipsis = (tok: PhpToken): boolean => tok.t === 'op' && tok.s === '...';
const isReadonly = (tok: PhpToken): boolean => tok.t === 'T_KW' && asciiLower(tok.s) === 'readonly';

/** PHP lexes `&` as the by-reference token only when a variable or `...` follows, spaces allowed */
function ampersandFollowed(tokens: PhpToken[], at: number): boolean {
	let k = at + 1;
	const space = tokens[k];
	if (space?.t === 'T_WHITESPACE' && /^[ \t]*$/.test(space.s)) k++;
	const next = tokens[k];
	return next !== undefined && (next.s.startsWith('$') || next.s === '...');
}

function skippedInType(tokens: PhpToken[], at: number): boolean {
	const tok = tokens[at] as PhpToken;
	if (!isArray(tok)) return false;
	if (SPACE.has(tok.t) || VISIBILITY.has(tok.t) || isEllipsis(tok) || isReadonly(tok))
		return true;
	return tok.t === 'T_AMPERSAND' && ampersandFollowed(tokens, at);
}

/** the nearest token after an index that is not whitespace or a comment */
function following(tokens: PhpToken[], index: number): number | null {
	for (let k = index + 1; k < tokens.length; k++) {
		if (!SPACE.has((tokens[k] as PhpToken).t)) return k;
	}
	return null;
}

/** the nearest token before an index that is not whitespace or a comment, or -1 */
function preceding(tokens: PhpToken[], index: number): number {
	for (let k = index - 1; k >= 0; k--) {
		if (!SPACE.has((tokens[k] as PhpToken).t)) return k;
	}
	return -1;
}

function previousIs(tokens: PhpToken[], index: number, kind: string): boolean {
	const before = preceding(tokens, index);
	return before >= 0 && (tokens[before] as PhpToken).t === kind;
}

/** the token that closes the one at `open`, or null when they never balance */
function matching(tokens: PhpToken[], open: number, up: string, down: string): number | null {
	let depth = 0;
	for (let k = open; k < tokens.length; k++) {
		const tok = tokens[k] as PhpToken;
		if (
			tok.t === up ||
			(up === '{' && (tok.t === 'T_CURLY_OPEN' || tok.t === 'T_DOLLAR_OPEN_CURLY_BRACES'))
		) {
			depth++;
		} else if (tok.t === down) {
			depth--;
			if (depth === 0) return k;
		}
	}
	return null;
}

/** resolves a class name token; a group or list `use` is not read, so its names stay as written */
function resolve(tok: PhpToken, namespace: string, imports: Map<string, string>): string {
	if (tok.t === 'T_NAME_FULLY_QUALIFIED') return ltrim(tok.s);
	if (tok.t === 'T_NAME_RELATIVE') {
		const rest = tok.s.slice('namespace\\'.length);
		return namespace === '' ? rest : `${namespace}\\${rest}`;
	}
	const cut = tok.s.indexOf('\\');
	const head = cut === -1 ? tok.s : tok.s.slice(0, cut);
	const imported = imports.get(asciiLower(head));
	if (imported !== undefined) return imported + (cut === -1 ? '' : tok.s.slice(head.length));
	return namespace === '' ? tok.s : `${namespace}\\${tok.s}`;
}

/** records a top-level `use` import under its lowercase alias; updates `imports` in place */
function readImport(tokens: PhpToken[], at: number, imports: Map<string, string>): void {
	const next = following(tokens, at);
	if (next === null || !NAME_TOKENS.has((tokens[next] as PhpToken).t)) return;
	const name = ltrim((tokens[next] as PhpToken).s);
	let alias: string | null = null;
	for (let k = next + 1; k < tokens.length && (tokens[k] as PhpToken).t !== ';'; k++) {
		const tok = tokens[k] as PhpToken;
		if (tok.t === ',' || tok.t === '{') return;
		if (tok.t === 'T_STRING' && previousIs(tokens, k, 'T_AS')) alias = tok.s;
	}
	const last = name.lastIndexOf('\\');
	alias ??= last === -1 ? name : name.slice(last + 1);
	imports.set(asciiLower(alias), name);
}

/** reads one class or interface header that starts at its keyword; null for `X::class`, anonymous or unparsed */
function readDeclaration(
	tokens: PhpToken[],
	at: number,
	namespace: string,
	imports: Map<string, string>
): Declaration | null {
	const before = preceding(tokens, at);
	if (before >= 0 && (tokens[before] as PhpToken).t === 'T_DOUBLE_COLON') return null;
	const name = following(tokens, at);
	if (name === null || (tokens[name] as PhpToken).t !== 'T_STRING') return null;
	const short = (tokens[name] as PhpToken).s;
	const fqn = namespace === '' ? short : `${namespace}\\${short}`;
	const parents: string[] = [];
	let reading = false;
	for (let k = name + 1; k < tokens.length; k++) {
		const tok = tokens[k] as PhpToken;
		if (tok.t === '{') {
			const close = matching(tokens, k, '{', '}');
			return close === null ? null : { fqn, parents, open: k, close };
		}
		if (!isArray(tok)) continue;
		if (tok.t === 'T_EXTENDS' || tok.t === 'T_IMPLEMENTS') reading = true;
		else if (reading && NAME_TOKENS.has(tok.t)) parents.push(resolve(tok, namespace, imports));
	}
	return null;
}

/** finds every named class and interface, with the namespace and imports in force at each */
function declarations(tokens: PhpToken[]): Declaration[] {
	const out: Declaration[] = [];
	let namespace = '';
	let imports = new Map<string, string>();
	const bodies: number[] = [];
	for (let i = 0; i < tokens.length; i++) {
		const tok = tokens[i] as PhpToken;
		if (!isArray(tok)) continue;
		while (bodies.length > 0 && i > (bodies[bodies.length - 1] as number)) bodies.pop();
		if (tok.t === 'T_NAMESPACE') {
			const next = following(tokens, i);
			const nextTok = next === null ? undefined : (tokens[next] as PhpToken);
			if (nextTok !== undefined && NAME_TOKENS.has(nextTok.t)) {
				namespace = ltrim(nextTok.s);
				imports = new Map();
			} else if (nextTok?.t === '{') {
				namespace = '';
				imports = new Map();
			}
		} else if (tok.t === 'T_USE' && bodies.length === 0) {
			readImport(tokens, i, imports);
		} else if (tok.t === 'T_CLASS' || tok.t === 'T_INTERFACE') {
			const declaration = readDeclaration(tokens, i, namespace, imports);
			if (declaration !== null) {
				out.push(declaration);
				bodies.push(declaration.close);
			}
		}
	}
	return out;
}

/** tells whether the modifiers before a function keyword include private */
function isPrivate(tokens: PhpToken[], fn: number): boolean {
	for (let k = fn - 1; k >= 0; k--) {
		const tok = tokens[k] as PhpToken;
		if (!isArray(tok)) return false;
		if (tok.t === 'T_PRIVATE') return true;
		if (!MODIFIERS.has(tok.t)) return false;
	}
	return false;
}

/** the tokens a type occupies, with the space after it when that space has no newline */
function removal(tokens: PhpToken[], types: number[], variable: number): number[] {
	const first = types[0] as number;
	const last = types[types.length - 1] as number;
	const remove = [...types];
	for (let k = first; k <= last; k++) remove.push(k);
	for (let k = last + 1; k < variable && (tokens[k] as PhpToken).t === 'T_WHITESPACE'; k++) {
		remove.push(k);
	}
	return [...new Set(remove)].filter((at) => {
		const tok = tokens[at] as PhpToken;
		return tok.t !== 'T_WHITESPACE' || !tok.s.includes('\n');
	});
}

/** reads one parameter between two indexes; null for an empty slot such as the one after a trailing comma */
function readParam(tokens: PhpToken[], from: number, to: number): Param | null {
	let depth = 0;
	let complex = false;
	const types: number[] = [];
	for (let k = from; k < to; k++) {
		const tok = tokens[k] as PhpToken;
		if (tok.t === 'T_VARIABLE' && depth === 0) {
			if (types.length === 0) return { typed: false, remove: [] };
			return { typed: true, remove: complex ? [] : removal(tokens, types, k) };
		}
		if (tok.t === '(' || tok.t === '[' || tok.t === 'T_ATTRIBUTE') {
			complex = complex || tok.t === '(';
			depth++;
		} else if (tok.t === ')' || tok.t === ']') {
			depth--;
		} else if (depth === 0 && !skippedInType(tokens, k)) {
			types.push(k);
		}
	}
	return null;
}

/** reads each parameter of the list between an opening and a closing parenthesis */
function params(tokens: PhpToken[], open: number, close: number): Param[] {
	const out: Param[] = [];
	let start = open + 1;
	let depth = 0;
	for (let k = open + 1; k <= close; k++) {
		const tok = tokens[k] as PhpToken;
		if (tok.t === '(' || tok.t === '[' || tok.t === '{' || tok.t === 'T_ATTRIBUTE') depth++;
		else if ((tok.t === ')' || tok.t === ']' || tok.t === '}') && k < close) depth--;
		if ((tok.t === ',' && depth === 0) || k === close) {
			const param = readParam(tokens, start, k);
			if (param !== null) out.push(param);
			start = k + 1;
		}
	}
	return out;
}

/** lists the methods declared directly in a body, with their parameters */
function methods(tokens: PhpToken[], declaration: Declaration): Method[] {
	const out: Method[] = [];
	let depth = 0;
	for (let i = declaration.open + 1; i < declaration.close; i++) {
		const tok = tokens[i] as PhpToken;
		if (tok.t === '{' || tok.t === 'T_CURLY_OPEN' || tok.t === 'T_DOLLAR_OPEN_CURLY_BRACES') {
			depth++;
		} else if (tok.t === '}') {
			depth--;
		} else if (depth === 0 && tok.t === 'T_FUNCTION') {
			let name = following(tokens, i);
			if (name !== null && (tokens[name] as PhpToken).t === 'T_AMPERSAND') {
				name = following(tokens, name);
			}
			if (name === null || (tokens[name] as PhpToken).t !== 'T_STRING') continue;
			const open = following(tokens, name);
			if (open === null || (tokens[open] as PhpToken).t !== '(') continue;
			const close = matching(tokens, open, '(', ')');
			if (close === null) continue;
			out.push({
				name: (tokens[name] as PhpToken).s,
				private: isPrivate(tokens, i),
				params: params(tokens, open, close)
			});
		}
	}
	return out;
}

/** tells whether any ancestor in the tree declares this parameter position with no type */
function parentLeavesUntyped(
	fqn: string,
	method: string,
	position: number,
	index: ParameterIndex
): boolean {
	const queue = [...(index.get(fqn)?.parents ?? [])];
	const seen = new Set([fqn]);
	while (queue.length > 0) {
		const name = queue.shift() as string;
		const entry = index.get(name);
		if (seen.has(name) || entry === undefined) continue;
		seen.add(name);
		const flags = entry.methods.get(method);
		if (flags !== undefined && (flags[position] ?? true) === false) return true;
		queue.push(...entry.parents);
	}
	return false;
}

/** lists the classes and interfaces of one source with their method parameter types */
export function indexParameterTypes(code: string): ParameterIndex {
	const tokens = tokenize(code);
	const out: ParameterIndex = new Map();
	for (const declaration of declarations(tokens)) {
		const methodFlags = new Map<string, boolean[]>();
		for (const method of methods(tokens, declaration)) {
			if (!method.private) {
				methodFlags.set(
					asciiLower(method.name),
					method.params.map((param) => param.typed)
				);
			}
		}
		out.set(declaration.fqn, { parents: declaration.parents, methods: methodFlags });
	}
	return out;
}

/** merges the index of every source in a tree; the first source to declare a name keeps it */
export function parameterTypeIndex(codes: Iterable<string>): ParameterIndex {
	const tree: ParameterIndex = new Map();
	for (const code of codes) {
		for (const [fqn, entry] of indexParameterTypes(code)) {
			if (!tree.has(fqn)) tree.set(fqn, entry);
		}
	}
	return tree;
}

/** removes the parameter types a parent in `index` leaves untyped; returns the source unchanged when none */
export function rewriteParameterTypes(code: string, index: ParameterIndex): string {
	const tokens = tokenize(code);
	const remove = new Set<number>();
	for (const declaration of declarations(tokens)) {
		if (declaration.parents.length === 0) continue;
		for (const method of methods(tokens, declaration)) {
			const name = asciiLower(method.name);
			if (method.private || name === '__construct') continue;
			method.params.forEach((param, position) => {
				if (
					param.remove.length > 0 &&
					parentLeavesUntyped(declaration.fqn, name, position, index)
				) {
					for (const at of param.remove) remove.add(at);
				}
			});
		}
	}
	if (remove.size === 0) return code;
	return tokens
		.filter((_, at) => !remove.has(at))
		.map((tok) => tok.s)
		.join('');
}

/**
 * Renames the global functions a legacy module defines under a name the host already defines.
 *
 * This is the delivery-time form of the PHP `CollisionRenamer`: it renames the declaration and each
 * plain or global-qualified call in the module's own files, and a string literal that names a
 * renamed function, because a string is how legacy code names a callback. A string passed to a hook
 * dispatcher is a hook name and stays. Method calls, property names, class constants, namespaced
 * names and every other function keep their names, and an import of a renamed function stays as
 * written and goes to the refusal list. Every line stays where it was. The PHP class is the
 * reference; `tests/ts/collisions.test.ts` holds this port to its output byte for byte.
 *
 * @module
 */
import { type PhpToken, tokenize } from './php-tokens.js';

/** the functions whose string arguments name a hook, so a string passed to them is never renamed */
export const HOOK_DISPATCHERS: readonly string[] = [
	'drupal_alter',
	'module_hook',
	'module_implements',
	'module_invoke',
	'module_invoke_all'
];

/** one declaration, call or string that was renamed; `kind` is `declaration`, `call` or `string` */
export type CollisionRenamed = {
	file: string;
	line: number;
	from: string;
	to: string;
	kind: string;
};

/** one string or import that names a listed function and stays as written, with why */
export type CollisionRefused = { file: string; line: number; reason: string };

/** what to prepend to a renamed function and which functions take hook names */
export type CollisionOptions = {
	prefix?: string;
	dispatchers?: readonly string[];
	/** rename calls and exact string names only; a declaration and a prefix string stay */
	forward?: boolean;
};

/** the rewritten sources, keyed like the input, with what was renamed and what stayed */
export type CollisionResult = {
	files: Record<string, string>;
	renamed: CollisionRenamed[];
	refused: CollisionRefused[];
};

const BLANK = ['T_WHITESPACE', 'T_COMMENT', 'T_DOC_COMMENT'];
const AFTER_NAME = [
	'T_OBJECT_OPERATOR',
	'T_NULLSAFE_OBJECT_OPERATOR',
	'T_DOUBLE_COLON',
	'T_NEW',
	'T_CONST',
	'T_NS_SEPARATOR'
];
const CLASS_LIKE = ['T_CLASS', 'T_INTERFACE', 'T_TRAIT', 'T_ENUM'];

const lower = (s: string): string => s.replace(/[A-Z]/g, (c) => c.toLowerCase());

/** the nearest token that is not blank in one direction, or null when none is left */
function neighbour(tokens: PhpToken[], index: number, step: 1 | -1): number | null {
	for (let i = index + step; i >= 0 && i < tokens.length; i += step) {
		if (!BLANK.includes((tokens[i] as PhpToken).t)) return i;
	}
	return null;
}

/** whether the nearest token before `index` has one of the kinds */
function follows(tokens: PhpToken[], index: number, kinds: readonly string[]): boolean {
	const before = neighbour(tokens, index, -1);
	return before !== null && kinds.includes((tokens[before] as PhpToken).t);
}

/** whether a name is the one a function declaration gives, past any reference signs */
function afterAmpersandFunction(tokens: PhpToken[], index: number): boolean {
	let before = neighbour(tokens, index, -1);
	while (before !== null && (tokens[before] as PhpToken).s === '&') {
		before = neighbour(tokens, before, -1);
	}
	return before !== null && (tokens[before] as PhpToken).t === 'T_FUNCTION';
}

/**
 * Whether a string is the left side of a concatenation that builds a renamed function name, such as
 * `'views_schema_' . $version`. It must end in an underscore, hold at least two, and start a name.
 */
function prefixesTarget(
	tokens: PhpToken[],
	index: number,
	bare: string,
	targets: ReadonlySet<string>
): boolean {
	const text = lower(bare);
	if (!text.endsWith('_') || text.split('_').length - 1 < 2) return false;
	const next = neighbour(tokens, index, 1);
	if (next === null || (tokens[next] as PhpToken).s !== '.') return false;
	for (const name of targets) if (name.startsWith(text)) return true;
	return false;
}

/**
 * Whether a token sits directly in the argument list of a hook dispatcher. The nearest open
 * parenthesis decides, an array literal is transparent, and any other enclosing construct ends it.
 */
function inDispatcherCall(tokens: PhpToken[], index: number, dispatchers: string[]): boolean {
	let depth = 0;
	for (let i = index - 1; i >= 0; i--) {
		const text = (tokens[i] as PhpToken).s;
		if (text === ')') {
			depth++;
			continue;
		}
		if (text === ';' || text === '{' || text === '}') return false;
		if (text !== '(') continue;
		if (depth > 0) {
			depth--;
			continue;
		}
		const callee = neighbour(tokens, i, -1);
		if (callee === null) return false;
		const token = tokens[callee] as PhpToken;
		if (token.t === 'T_ARRAY') continue;
		return token.t === 'T_STRING' && dispatchers.includes(lower(token.s));
	}
	return false;
}

function renameFile(
	path: string,
	code: string,
	targets: Set<string>,
	prefix: string,
	dispatchers: string[],
	forward: boolean,
	renamed: CollisionRenamed[],
	refused: CollisionRefused[]
): string {
	const tokens = tokenize(code);
	const replace = new Map<number, string>();
	const stack: string[] = [];
	let pendingClass = false;
	for (const [index, token] of tokens.entries()) {
		if (
			token.t === '{' ||
			token.t === 'T_CURLY_OPEN' ||
			token.t === 'T_DOLLAR_OPEN_CURLY_BRACES'
		) {
			stack.push(pendingClass && token.t === '{' ? 'class' : 'other');
			pendingClass = false;
			continue;
		}
		if (token.t === '}') {
			stack.pop();
			continue;
		}
		if (CLASS_LIKE.includes(token.t)) {
			pendingClass = !follows(tokens, index, ['T_DOUBLE_COLON']);
			continue;
		}
		let lead: string;
		if (token.t === 'T_STRING') lead = '';
		else if (token.t === 'T_NAME_FULLY_QUALIFIED' && !token.s.slice(1).includes('\\'))
			lead = '\\';
		else continue;
		const bare = token.s.slice(lead.length);
		if (!targets.has(lower(bare))) continue;
		if (follows(tokens, index, AFTER_NAME)) continue;
		const next = neighbour(tokens, index, 1);
		const nextText = next === null ? '' : (tokens[next] as PhpToken).s;
		let kind: string;
		if (follows(tokens, index, ['T_FUNCTION']) || afterAmpersandFunction(tokens, index)) {
			if (stack.includes('class')) continue;
			if (nextText !== '(') {
				refused.push({
					file: path,
					line: token.line,
					reason: 'import of a renamed function'
				});
				continue;
			}
			if (forward) continue;
			kind = 'declaration';
		} else if (nextText === '(') {
			kind = 'call';
		} else {
			continue;
		}
		const to = lead + prefix + bare;
		replace.set(index, to);
		renamed.push({ file: path, line: token.line, from: lead + bare, to, kind });
	}
	for (const [index, token] of tokens.entries()) {
		if (token.t !== 'T_CONSTANT_ENCAPSED_STRING') continue;
		const quote = token.s[0] as string;
		const bare = token.s.slice(1, -1);
		const prefixOnly = !forward && prefixesTarget(tokens, index, bare, targets);
		if (!targets.has(lower(bare)) && !prefixOnly) continue;
		if (inDispatcherCall(tokens, index, dispatchers)) {
			refused.push({
				file: path,
				line: token.line,
				reason: 'hook name passed to a hook dispatcher'
			});
			continue;
		}
		const to = quote + prefix + bare + quote;
		replace.set(index, to);
		renamed.push({ file: path, line: token.line, from: token.s, to, kind: 'string' });
	}
	return tokens.map((token, index) => replace.get(index) ?? token.s).join('');
}

/**
 * Renames the listed functions in every file of one module.
 *
 * `files` maps a path inside the module to its source and `names` lists the functions to rename, in
 * any case. Each file gets the same prefix, so a declaration and its calls still match. The answer
 * holds the rewritten sources, keyed like `files` and in the same order, and the `renamed` and
 * `refused` rows in the order the PHP class reports them. A path that is a whole number would sort
 * ahead of the others in a JavaScript object, which PHP does not do; module paths are not numbers.
 */
export function renameCollisions(
	files: Readonly<Record<string, string>>,
	names: readonly string[],
	options: CollisionOptions = {}
): CollisionResult {
	const prefix = options.prefix ?? 'anachron_';
	const dispatchers = (options.dispatchers ?? HOOK_DISPATCHERS).map(lower);
	const forward = options.forward ?? false;
	const targets = new Set(names.map(lower));
	const renamed: CollisionRenamed[] = [];
	const refused: CollisionRefused[] = [];
	const out = Object.fromEntries(
		Object.entries(files).map(([path, code]) => [
			path,
			renameFile(path, code, targets, prefix, dispatchers, forward, renamed, refused)
		])
	);
	return { files: out, renamed, refused };
}

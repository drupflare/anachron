/**
 * Lists the functions and classes of a module that share a global name with Drupal core.
 *
 * This is the TypeScript form of `scripts/inventory/symbols.php` and the matching in
 * `scripts/core-collisions.ts`, with the module given as a map of path to source, so a Worker can
 * run it without a filesystem. A collision is a module's procedural name that core also declares
 * with no namespace; a `hook_` stub and a namespaced name never collide. The location is the first
 * file, in directory order, whose line declares the name. `tests/ts/core-collisions.test.ts` holds
 * the lists to the PHP script's output.
 *
 * @module
 */
import { tokenize, type PhpToken } from './php-tokens.js';
import { CORE_GLOBAL_SYMBOLS } from './generated/core-symbols.js';

/** the declared names of one tree; a namespaced name carries its namespace */
export type Symbols = { functions: string[]; classes: string[] };

/** one module name that core also declares, with where the module declares it */
export type Collision = { kind: 'function' | 'class'; name: string; location: string };

const SKIP = /(^|\/)(vendor|node_modules|\.git|tests?|Tests?|fixtures?)(\/|$)/;
const PHP_FILE = /\.(php|inc|module|install|theme|engine|profile|test)$/;
const SPACE = new Set(['T_WHITESPACE', 'T_COMMENT', 'T_DOC_COMMENT']);
const AMPERSAND = 'T_AMPERSAND';

/** the nearest token after an index that is not whitespace or a comment, or -1 */
function following(tokens: PhpToken[], index: number): number {
	for (let k = index + 1; k < tokens.length; k++) {
		if (!SPACE.has((tokens[k] as PhpToken).t)) return k;
	}
	return -1;
}

/** the names one source declares; a function in a class body is a method and is not listed */
function declared(src: string, into: Symbols): void {
	const tokens = tokenize(src);
	let namespace = '';
	const stack: ('class' | 'other')[] = [];
	let pendingClass = false;
	for (let i = 0; i < tokens.length; i++) {
		const tok = tokens[i] as PhpToken;
		if (tok.t === '{') {
			stack.push(pendingClass ? 'class' : 'other');
			pendingClass = false;
			continue;
		}
		if (tok.t === '}') {
			stack.pop();
			continue;
		}
		if (tok.t === 'T_CURLY_OPEN' || tok.t === 'T_DOLLAR_OPEN_CURLY_BRACES') {
			stack.push('other');
		} else if (tok.t === 'T_NAMESPACE') {
			const next = following(tokens, i);
			const name = next === -1 ? undefined : (tokens[next] as PhpToken);
			if (name?.t === 'T_STRING' || name?.t === 'T_NAME_QUALIFIED') namespace = name.s;
			else if (name?.t === '{') namespace = '';
		} else if (
			tok.t === 'T_CLASS' ||
			tok.t === 'T_INTERFACE' ||
			tok.t === 'T_TRAIT' ||
			tok.t === 'T_ENUM'
		) {
			let before = i - 1;
			while (before >= 0 && (tokens[before] as PhpToken).t === 'T_WHITESPACE') before--;
			if (before >= 0 && (tokens[before] as PhpToken).t === 'T_DOUBLE_COLON') continue;
			pendingClass = true;
			const next = following(tokens, i);
			const name = next === -1 ? undefined : (tokens[next] as PhpToken);
			if (name?.t === 'T_STRING') into.classes.push(prefixed(namespace, name.s));
		} else if (tok.t === 'T_FUNCTION') {
			if (stack.includes('class')) continue;
			let next = following(tokens, i);
			if (next !== -1 && (tokens[next] as PhpToken).t === AMPERSAND)
				next = following(tokens, next);
			const name = next === -1 ? undefined : (tokens[next] as PhpToken);
			if (name?.t === 'T_STRING') into.functions.push(prefixed(namespace, name.s));
		}
	}
}

function prefixed(namespace: string, name: string): string {
	return namespace === '' ? name : `${namespace}\\${name}`;
}

/** the functions and classes a module declares, as the PHP inventory lists them: unique and sorted */
export function moduleSymbols(files: ReadonlyMap<string, string>): Symbols {
	const found: Symbols = { functions: [], classes: [] };
	for (const [path, src] of files) {
		if (SKIP.test(path) || !PHP_FILE.test(path)) continue;
		declared(src, found);
	}
	const unique = (names: string[]): string[] => [...new Set(names)].sort();
	return { functions: unique(found.functions), classes: unique(found.classes) };
}

/** the module names that core declares globally, sorted the way the PHP script sorts them */
export function matchNames(
	module: Symbols,
	core: Symbols = CORE_GLOBAL_SYMBOLS
): { kind: 'function' | 'class'; name: string }[] {
	const out: { kind: 'function' | 'class'; name: string }[] = [];
	for (const [kind, mine, theirs] of [
		['function', module.functions, core.functions],
		['class', module.classes, core.classes]
	] as const) {
		// PHP function and class names are case-insensitive, so both sides compare lowercased
		const names = new Set(theirs.filter((n) => !n.includes('\\')).map((n) => n.toLowerCase()));
		for (const name of mine) {
			if (name.includes('\\') || /^hook_/i.test(name)) continue;
			if (names.has(name.toLowerCase())) out.push({ kind, name });
		}
	}
	return out.sort((a, b) => (a.kind + a.name).localeCompare(b.kind + b.name));
}

/** directory order: each directory's names in byte order, a directory's contents before the next name */
function directoryOrder(a: string, b: string): number {
	const x = a.split('/');
	const y = b.split('/');
	for (let i = 0; i < Math.min(x.length, y.length); i++) {
		if (x[i] !== y[i]) return (x[i] as string) < (y[i] as string) ? -1 : 1;
	}
	return x.length - y.length;
}

/** the first declaration of each name, as `path:line` relative to the module root */
export function locate(
	files: ReadonlyMap<string, string>,
	collisions: { kind: 'function' | 'class'; name: string }[]
): Collision[] {
	const lines = [...files.keys()]
		.filter((path) => !SKIP.test(path) && PHP_FILE.test(path))
		.sort(directoryOrder)
		.map((path) => ({ path, lines: (files.get(path) as string).split('\n') }));
	return collisions.map((c) => {
		const re =
			c.kind === 'function'
				? new RegExp(`^\\s*function\\s+&?${c.name}\\s*\\(`, 'i')
				: new RegExp(
						`^\\s*(?:abstract\\s+|final\\s+)?(?:class|interface|trait|enum)\\s+${c.name}\\b`,
						'i'
					);
		for (const file of lines) {
			const at = file.lines.findIndex((line) => re.test(line));
			if (at !== -1) return { ...c, location: `${file.path}:${at + 1}` };
		}
		return { ...c, location: 'not located' };
	});
}

/** the collisions between a module's sources and core's global names */
export function coreCollisions(
	files: ReadonlyMap<string, string>,
	core: Symbols = CORE_GLOBAL_SYMBOLS
): Collision[] {
	return locate(files, matchNames(moduleSymbols(files), core));
}

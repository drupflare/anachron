/**
 * The collision move of `bin/convert-info.php --rename-core-collisions`, as a pure function over a
 * module's files: the names a moved module declares, the core-colliding renames in its runtime
 * files, and the `$module` literals that follow its alias.
 *
 * This is the TypeScript form of `src/Drupal/Extension/CollisionIngest.php`. A directory is a map
 * of path to source, with each path relative to that directory, so a Worker can run it with no
 * filesystem. Each function returns the files it changed, and the caller writes them back. The PHP
 * class is the reference; `tests/ts/collision-ingest.test.ts` holds this port to its output.
 *
 * @module
 */
import {
	HOOK_DISPATCHERS,
	renameCollisions,
	type CollisionOptions,
	type CollisionRefused,
	type CollisionRenamed
} from './collisions.js';
import { type PhpToken, tokenize } from './php-tokens.js';

/** Drupal 7 machine names that Drupal 11 core also uses, with the names a moved module takes */
export const MODULE_ALIASES: ReadonlyMap<string, string> = new Map([
	['link', 'anachron_link'],
	['media', 'anachron_media'],
	['migrate', 'anachron_migrate'],
	['views', 'anachron_views'],
	['views_ui', 'anachron_views_ui']
]);

/** the sources of a directory, keyed by their path relative to it */
export type Sources = ReadonlyMap<string, string>;

/** what an apply changed and what it refused */
export type CollisionApply = {
	changed: Map<string, string>;
	renamed: CollisionRenamed[];
	refused: CollisionRefused[];
};

export const RUNTIME = /\.(php|inc|module|install|theme|engine|profile)$/;
const SKIPPED = /(^|\/)(tests?|fixtures?)(\/|$)/;
const BLANK = new Set(['T_WHITESPACE', 'T_COMMENT', 'T_DOC_COMMENT']);
const CLASS_KINDS = new Set(['T_CLASS', 'T_INTERFACE', 'T_TRAIT', 'T_ENUM']);
const EQUALITY = new Set(['==', '!=', '<>', '===', '!==']);
const ACCESSORS = new Set([
	'T_OBJECT_OPERATOR',
	'T_NULLSAFE_OBJECT_OPERATOR',
	'T_DOUBLE_COLON',
	'[',
	'('
]);

const asciiLower = (s: string): string => s.replace(/[A-Z]/g, (c) => c.toLowerCase());

/** tells whether a path is under one of the directories, which are relative like the paths */
function under(path: string, dirs: readonly string[]): boolean {
	return dirs.some((dir) => path.startsWith(`${dir.replace(/\/+$/, '')}/`));
}

/** the runtime PHP files of a directory in byte order, minus the skipped ones */
function runtimeFiles(files: Sources, skip: readonly string[] = []): [string, string][] {
	return [...files]
		.filter(
			([path]) =>
				RUNTIME.test(path) &&
				!SKIPPED.test(path) &&
				!path.endsWith('.api.php') &&
				!under(path, skip)
		)
		.sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0));
}

/** the nearest token before or after an index that is not blank, or null at the end of the list */
function neighbour(tokens: readonly PhpToken[], at: number, step: 1 | -1): number | null {
	for (let k = at + step; k >= 0 && k < tokens.length; k += step) {
		if (!BLANK.has((tokens[k] as PhpToken).t)) return k;
	}
	return null;
}

/** the names of the functions a source declares outside any class body, in source order */
function declaredFunctions(code: string): string[] {
	const tokens = tokenize(code);
	const names: string[] = [];
	let depth = 0;
	const classes: number[] = [];
	let pendingClass = false;
	tokens.forEach((tok, at) => {
		if (tok.t === '{' || tok.t === 'T_CURLY_OPEN' || tok.t === 'T_DOLLAR_OPEN_CURLY_BRACES') {
			depth++;
			if (pendingClass) {
				classes.push(depth);
				pendingClass = false;
			}
		} else if (tok.t === '}') {
			if (classes.length > 0 && classes[classes.length - 1] === depth) classes.pop();
			depth--;
		} else if (CLASS_KINDS.has(tok.t)) {
			const before = neighbour(tokens, at, -1);
			pendingClass = before === null || (tokens[before] as PhpToken).t !== 'T_DOUBLE_COLON';
		} else if (tok.t === 'T_FUNCTION' && classes.length === 0) {
			let next = neighbour(tokens, at, 1);
			while (next !== null && (tokens[next] as PhpToken).t === 'T_AMPERSAND') {
				next = neighbour(tokens, next, 1);
			}
			if (next !== null && (tokens[next] as PhpToken).t === 'T_STRING') {
				names.push((tokens[next] as PhpToken).s);
			}
		}
	});
	return names;
}

/**
 * The functions an aliased module declares under its Drupal 7 name, each starting with one of the
 * module names. A `*_hook_name` function keeps its name, and so does one in a nested module that has
 * its own info file, since that module is not renamed.
 */
export function declaredNames(files: Sources, legacy: readonly string[]): string[] {
	const nested: string[] = [];
	for (const path of files.keys()) {
		const slash = path.lastIndexOf('/');
		const base = path.slice(slash + 1);
		const info = /\.info(\.yml)?$/.exec(base);
		if (info === null || slash === -1) continue;
		const name = base.slice(0, info.index);
		if (!legacy.includes(name)) nested.push(path.slice(0, slash));
	}
	const names: string[] = [];
	for (const [, code] of runtimeFiles(files, nested)) {
		for (const fn of declaredFunctions(code)) {
			if (fn.endsWith('_hook_name')) continue;
			const lower = asciiLower(fn);
			if (legacy.some((module) => lower.startsWith(`${module}_`))) names.push(fn);
		}
	}
	return [...new Set(names)];
}

/**
 * Renames the listed functions in the runtime files of a directory, with the `anachron_` prefix
 * and the hook dispatchers of the PHP class. The skipped directories keep their files.
 */
export function applyCollisions(
	files: Sources,
	names: readonly string[],
	skip: readonly string[] = []
): CollisionApply {
	return renameIn(files, names, skip, { prefix: 'anachron_' });
}

/**
 * The Drupal 11 core functions that Drupal 7 views and media also declare, which a Drupal 7 caller
 * reaches through `anachron_via_NAME`. The list is `coreCollisions()` over Drupal 7 views and media.
 * `PHP CollisionIngest::FORWARDED` holds the same names, and `tests/ts/collision-ingest.test.ts`
 * holds the two equal.
 */
export const FORWARDED: readonly string[] = [
	'_views_query_tag_alter_condition',
	'media_install',
	'template_preprocess_views_exposed_form',
	'template_preprocess_views_ui_display_tab_bucket',
	'template_preprocess_views_ui_display_tab_setting',
	'template_preprocess_views_ui_view_preview_section',
	'template_preprocess_views_view',
	'template_preprocess_views_view_field',
	'template_preprocess_views_view_fields',
	'template_preprocess_views_view_grid',
	'template_preprocess_views_view_grouping',
	'template_preprocess_views_view_list',
	'template_preprocess_views_view_row_rss',
	'template_preprocess_views_view_rss',
	'template_preprocess_views_view_summary',
	'template_preprocess_views_view_summary_unformatted',
	'template_preprocess_views_view_table',
	'template_preprocess_views_view_unformatted',
	'views_add_contextual_links',
	'views_element_validate_tags',
	'views_embed_view',
	'views_get_current_view',
	'views_get_view_result',
	'views_install',
	'views_invalidate_cache',
	'views_set_current_view',
	'views_ui_add_ajax_trigger',
	'views_ui_add_ajax_wrapper',
	'views_ui_add_limited_validation',
	'views_ui_ajax_update_form',
	'views_ui_build_form_url',
	'views_ui_contextual_links_suppress',
	'views_ui_contextual_links_suppress_pop',
	'views_ui_contextual_links_suppress_push',
	'views_ui_form_button_was_clicked',
	'views_ui_nojs_submit',
	'views_ui_standard_display_dropdown',
	'views_ui_view_preview_section_display_category_links',
	'views_ui_view_preview_section_handler_links',
	'views_ui_view_preview_section_rows_links',
	'views_view_is_disabled',
	'views_view_is_enabled'
];

/**
 * Points each Drupal 7 call of a forwarded core function at its `anachron_via_` forwarder, in the
 * runtime files that are not skipped. Mirrors `CollisionIngest::forward()`.
 */
export function forwardCallers(files: Sources, skip: readonly string[] = []): CollisionApply {
	return renameIn(files, FORWARDED, skip, { prefix: 'anachron_via_', forward: true });
}

function renameIn(
	files: Sources,
	names: readonly string[],
	skip: readonly string[],
	options: CollisionOptions
): CollisionApply {
	const sources = runtimeFiles(files, skip);
	const result = renameCollisions(Object.fromEntries(sources), names, {
		dispatchers: HOOK_DISPATCHERS,
		...options
	});
	const changed = new Map<string, string>();
	for (const [path, code] of sources) {
		const out = result.files[path] as string;
		if (out !== code) changed.set(path, out);
	}
	return { changed, renamed: result.renamed, refused: result.refused };
}

/** tells whether the token at an index is one side of an equality test on a `*module*` variable */
function comparesModuleVariable(tokens: readonly PhpToken[], at: number): boolean {
	const left = neighbour(tokens, at, -1);
	const right = neighbour(tokens, at, 1);
	let variable: number | null;
	if (left !== null && isEquality(tokens[left] as PhpToken)) {
		variable = neighbour(tokens, left, -1);
	} else if (right !== null && isEquality(tokens[right] as PhpToken)) {
		variable = neighbour(tokens, right, 1);
	} else {
		return false;
	}
	if (variable === null) return false;
	const name = tokens[variable] as PhpToken;
	if (name.t !== 'T_VARIABLE' || !/module/i.test(name.s)) return false;
	const next = neighbour(tokens, variable, 1);
	return next === null || !ACCESSORS.has((tokens[next] as PhpToken).t);
}

function isEquality(tok: PhpToken): boolean {
	return tok.t === 'op' && EQUALITY.has(tok.s);
}

/** renames each module literal, in the source, that is compared with a module variable */
function aliasLiterals(code: string): string {
	const tokens = tokenize(code);
	tokens.forEach((tok, at) => {
		if (tok.t !== 'T_CONSTANT_ENCAPSED_STRING') return;
		const quote = tok.s[0];
		const name = tok.s.slice(1, -1);
		const alias = MODULE_ALIASES.get(name);
		if (
			alias !== undefined &&
			tok.s === `${quote}${name}${quote}` &&
			comparesModuleVariable(tokens, at)
		) {
			tokens[at] = { ...tok, s: `${quote}${alias}${quote}` };
		}
	});
	return tokens.map((tok) => tok.s).join('');
}

/** the `$module` literals of a directory that name a moved module, with the alias they take */
export function aliasModuleLiterals(files: Sources): Map<string, string> {
	const changed = new Map<string, string>();
	for (const [path, code] of runtimeFiles(files)) {
		const out = aliasLiterals(code);
		if (out !== code) changed.set(path, out);
	}
	return changed;
}

const ROW_LOAD_MEMBER = new Set([
	'T_FUNCTION',
	'T_OBJECT_OPERATOR',
	'T_NULLSAFE_OBJECT_OPERATOR',
	'T_DOUBLE_COLON'
]);

/** renames the entity_load calls inside a function or method named get_result_entities */
function renameRowLoads(code: string): string {
	const tokens = tokenize(code);
	let depth = 0;
	let body: number | null = null;
	let pending = false;
	tokens.forEach((tok, at) => {
		if (tok.t === '{' || tok.t === 'T_CURLY_OPEN' || tok.t === 'T_DOLLAR_OPEN_CURLY_BRACES') {
			depth++;
			if (pending) {
				body = depth;
				pending = false;
			}
		} else if (tok.t === '}') {
			if (body === depth) body = null;
			depth--;
		} else if (tok.t === ';') {
			pending = false;
		} else if (tok.t === 'T_FUNCTION') {
			let next = neighbour(tokens, at, 1);
			while (next !== null && (tokens[next] as PhpToken).t === 'T_AMPERSAND') {
				next = neighbour(tokens, next, 1);
			}
			pending = next !== null && (tokens[next] as PhpToken).s === 'get_result_entities';
		} else if (body !== null && tok.t === 'T_STRING' && tok.s === 'entity_load') {
			const before = neighbour(tokens, at, -1);
			const after = neighbour(tokens, at, 1);
			const member = before !== null && ROW_LOAD_MEMBER.has((tokens[before] as PhpToken).t);
			if (after !== null && (tokens[after] as PhpToken).t === '(' && !member) {
				tokens[at] = { ...tok, s: 'anachron_load_row_entities' };
			}
		}
	});
	return tokens.map((tok) => tok.s).join('');
}

/** the entity_load calls inside each get_result_entities() function, with the row loader they take */
export function rowLoads(files: Sources): Map<string, string> {
	const changed = new Map<string, string>();
	for (const [path, code] of runtimeFiles(files)) {
		const out = renameRowLoads(code);
		if (out !== code) changed.set(path, out);
	}
	return changed;
}

const THEME_KEYS = new Set(["'#theme'", '"#theme"']);
const OPENERS = new Set(['(', '[', '{', 'T_CURLY_OPEN', 'T_DOLLAR_OPEN_CURLY_BRACES']);
const CLOSERS = new Set([')', ']', '}']);
const SEARCH_CALLS = new Set(['searchExpression', 'condition']);

/** tells whether a theme hook name starts with the Drupal 7 name of a renamed module */
function isRenamedHook(name: string): boolean {
	return [...MODULE_ALIASES.keys()].some((legacy) => name.startsWith(`${legacy}_`));
}

/** renames a theme hook string in a '#theme' key when the hook belongs to a renamed module */
function renameThemeHooks(code: string): string {
	const tokens = tokenize(code);
	tokens.forEach((tok, at) => {
		if (tok.t !== 'T_CONSTANT_ENCAPSED_STRING' || !THEME_KEYS.has(tok.s)) return;
		let next = neighbour(tokens, at, 1);
		if (next === null) return;
		if ((tokens[next] as PhpToken).s === ']') {
			next = neighbour(tokens, next, 1);
			if (next === null || (tokens[next] as PhpToken).s !== '=') return;
		} else if ((tokens[next] as PhpToken).s !== '=>') {
			return;
		}
		const value = neighbour(tokens, next, 1);
		if (value === null || (tokens[value] as PhpToken).t !== 'T_CONSTANT_ENCAPSED_STRING')
			return;
		const end = neighbour(tokens, value, 1);
		if (end === null || ![',', ']', ')', ';'].includes((tokens[end] as PhpToken).t)) return;
		const literal = (tokens[value] as PhpToken).s;
		const quote = literal[0];
		const name = literal.slice(1, -1);
		if (isRenamedHook(name) && literal === `${quote}${name}${quote}`) {
			tokens[value] = {
				...(tokens[value] as PhpToken),
				s: `${quote}anachron_${name}${quote}`
			};
		}
	});
	return tokens.map((tok) => tok.s).join('');
}

/** the first and last index of each argument of the call whose '(' is at `open` */
function argumentRanges(tokens: readonly PhpToken[], open: number): [number, number][] {
	const args: [number, number][] = [];
	let depth = 0;
	let start = open + 1;
	for (let k = open; k < tokens.length; k++) {
		const t = (tokens[k] as PhpToken).t;
		if (OPENERS.has(t)) {
			depth++;
		} else if (CLOSERS.has(t)) {
			depth--;
			if (depth === 0) {
				args.push([start, k - 1]);
				break;
			}
		} else if (t === ',' && depth === 1) {
			args.push([start, k - 1]);
			start = k + 1;
		}
	}
	return args;
}

/** the first and last index in a range that are not space or a comment, or null when there are none */
function significantSpan(
	tokens: readonly PhpToken[],
	[start, end]: [number, number]
): [number, number] | null {
	let first: number | null = null;
	let last: number | null = null;
	for (let k = start; k <= end; k++) {
		if (BLANK.has((tokens[k] as PhpToken).t)) continue;
		if (first === null) first = k;
		last = k;
	}
	return first === null || last === null ? null : [first, last];
}

/** tells whether a range of tokens is the search_index type column */
function isSearchTypeColumn(tokens: readonly PhpToken[], [start, end]: [number, number]): boolean {
	let text = '';
	for (let k = start; k <= end; k++) text += (tokens[k] as PhpToken).s;
	return text.includes('$search_index.type');
}

/** wraps the search type argument of searchExpression() and of a search_index type condition */
function renameSearchTypes(code: string): string {
	const tokens = tokenize(code);
	const before = new Map<number, string>();
	const after = new Map<number, string>();
	tokens.forEach((tok, at) => {
		if (tok.t !== 'T_STRING' || !SEARCH_CALLS.has(tok.s)) return;
		const prev = neighbour(tokens, at, -1);
		const open = neighbour(tokens, at, 1);
		if (
			prev === null ||
			(tokens[prev] as PhpToken).t !== 'T_OBJECT_OPERATOR' ||
			open === null ||
			(tokens[open] as PhpToken).t !== '('
		) {
			return;
		}
		const args = argumentRanges(tokens, open);
		if (args.length < 2) return;
		if (tok.s === 'condition' && !isSearchTypeColumn(tokens, args[0] as [number, number]))
			return;
		const span = significantSpan(tokens, args[1] as [number, number]);
		if (span === null) return;
		before.set(span[0], 'anachron_search_type(');
		after.set(span[1], ')');
	});
	return tokens.map((tok, at) => (before.get(at) ?? '') + tok.s + (after.get(at) ?? '')).join('');
}

/** the '#theme' hook strings of a directory that name a renamed module's hook, with the alias they take */
export function themeHooks(files: Sources): Map<string, string> {
	const changed = new Map<string, string>();
	for (const [path, code] of runtimeFiles(files)) {
		const out = renameThemeHooks(code);
		if (out !== code) changed.set(path, out);
	}
	return changed;
}

/** the search type arguments of a directory, each wrapped in anachron_search_type() */
export function searchTypes(files: Sources): Map<string, string> {
	const changed = new Map<string, string>();
	for (const [path, code] of runtimeFiles(files)) {
		const out = renameSearchTypes(code);
		if (out !== code) changed.set(path, out);
	}
	return changed;
}

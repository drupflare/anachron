/**
 * The load-time rewrite, split into a build step and a per-file step.
 *
 * `buildContext()` reads every original file once and returns the cross-file facts the rewrite
 * needs as plain JSON. `rewriteFile()` rewrites one file from its own source and its slice of that
 * context, so a file can be re-rewritten without the rest of the upload. `createLoader()` wraps
 * the two. Nothing here touches the filesystem, and the output does not depend on input order.
 */
import {
	aliasModuleLiterals,
	applyCollisions,
	declaredNames,
	forwardCallers,
	MODULE_ALIASES,
	RUNTIME,
	rowLoads,
	searchTypes,
	themeHooks
} from './collision-ingest.js';
import type { CollisionRefused, CollisionRenamed } from './collisions.js';
import { parseInfoFormat } from './drupal-info-format.js';
import { extensionEra } from './extension-era.js';
import { rewriteAddIndex } from './legacy-add-index.js';
import { rewriteConfigExport } from './legacy-config-export.js';
import { rewriteDbSelect } from './legacy-db-select.js';
import { rewriteDispatch } from './legacy-dispatch.js';
import { rewriteDisplayOptions } from './legacy-display.js';
import { rewriteHookInfo } from './legacy-hook-info.js';
import { rewriteImports } from './legacy-import.js';
import { rewriteIncludes } from './legacy-include.js';
import { convertInfo, kindOf, toYaml } from './legacy-info-converter.js';
import { LOAD_VERSION } from './load-version.js';
import {
	indexParameterTypes,
	parameterTypeIndex,
	rewriteParameterTypes,
	type ParameterIndex
} from './parameter-type.js';
import type { TreeConverted, TreeInfo, TreeOptions, TreeRefused } from './rewrite-tree.js';
import { rewriteServicePhp, rewriteServiceYaml } from './service-drift.js';
import { D7_ARRAY_CALLS, rewriteSyntax } from './syntax-rewriter.js';
import { dedupeYamlKeys } from './yaml-duplicates.js';

/** a moved module directory: where it goes and the legacy modules it holds */
export type AliasDir = { newDir: string; legacy: string; alias: string; modules: string[] };

/** what one `.info` file needs from its directory and from the moved modules */
export type InfoFacts = {
	name: string;
	hasYml: boolean;
	hasTheme: boolean;
	hasTemplate: boolean;
	exts: string[];
	moved: [string, string][];
};

/** one class's parents and, per method, whether each parameter is typed */
export type IndexEntry = { parents: string[]; methods: [string, boolean[]][] };

/** the cross-file facts one input file uses, all plain JSON */
export type FileContext = {
	target: string;
	drupal7: boolean;
	/** false under a Drupal 8 or later extension, whose calls to a renamed name mean core's */
	callers: boolean;
	/** Drupal 7 and outside an alias directory: forwarded core calls go through a forwarder */
	forward: boolean;
	/** true under an extension that admits Drupal 11 or later only: its files pass through unchanged */
	passthrough: boolean;
	names: string[];
	aliasDirs: string[];
	info: InfoFacts | null;
	index: [string, IndexEntry][];
	config: [string, string][];
};

/** the build step's answer: every file's context plus the tree-level facts for the report */
export type LoadContext = {
	version: string;
	files: Record<string, FileContext>;
	owners: Record<string, string>;
	aliasDirs: AliasDir[];
	movedModules: TreeInfo['movedModules'];
	sharedDirectory: TreeInfo['sharedDirectory'];
	coreCollisionSkipped: TreeInfo['coreCollisionSkipped'];
};

export type AliasPass = { dir: string; renamed: CollisionRenamed[]; refused: CollisionRefused[] };
export type CallerPass = { renamed: CollisionRenamed[]; refused: CollisionRefused[] };

/** one path a file writes, with what its rewrite did to it */
export type FileOutput = {
	path: string;
	body: string;
	aliasPasses: AliasPass[];
	callers: CallerPass | null;
	changed: boolean;
	php: boolean;
	refused: TreeRefused[];
};

export type FileRewrite = {
	outputs: FileOutput[];
	hookInfoWrapped: boolean;
	converted: TreeConverted | null;
};

const SYNTAX_EXTENSIONS = new Set([
	'php',
	'module',
	'inc',
	'install',
	'theme',
	'engine',
	'profile'
]);
const HOOK_EXTENSIONS = new Set(['module', 'inc', 'install', 'profile', 'theme']);
const MOVED_ENTRY_EXTENSIONS = new Set(['info', 'module', 'install', 'theme', 'profile']);
const REWRITABLE = /\.(php|inc|module|install|theme|engine|profile|yml|yaml|info)$/;
const REQUEST_TIME = '\\anachron_request_time()';
const CONFIG_MARK = '@ConfigEntityType(';
const NAMESPACE = /(?:^|(?<=\n))namespace Drupal\\([a-z0-9_]+)\\/;
const THEME_COPY = "<?php\n\nrequire_once __DIR__ . '/template.php';\n";

type Convert = Pick<FileContext, 'target' | 'info'>;

function dirOf(path: string): string {
	const at = path.lastIndexOf('/');
	return at === -1 ? '.' : path.slice(0, at);
}

function baseOf(path: string): string {
	return path.slice(path.lastIndexOf('/') + 1);
}

function extOf(path: string): string {
	const base = baseOf(path);
	const dot = base.lastIndexOf('.');
	return dot === -1 ? '' : base.slice(dot + 1);
}

function pathIn(dir: string, name: string): string {
	return dir === '.' ? name : `${dir}/${name}`;
}

function sorted(paths: Iterable<string>): string[] {
	return [...paths].sort();
}

/** the entries under a directory, keyed by their path inside it */
function subtree(files: ReadonlyMap<string, string>, dir: string): Map<string, string> {
	const prefix = `${dir}/`;
	const out = new Map<string, string>();
	for (const [path, body] of files) {
		if (path.startsWith(prefix)) out.set(path.slice(prefix.length), body);
	}
	return out;
}

/**
 * Tells whether a file can change at all. A file that is not PHP, YAML or `.info` and stays where it
 * is passes through every stage unchanged, so it is never tokenized. This is exact, not a guess: the
 * runtime, syntax and YAML rewriters all select their files by these extensions.
 */
export function needsRewrite(path: string, file: Pick<FileContext, 'target'>): boolean {
	return file.target !== path || REWRITABLE.test(path);
}

/** the moves of `convert-info.php`: which directories move, where each file lands, and the alias table */
function planMoves(
	files: string[],
	options: TreeOptions
): {
	movedTo: Map<string, string>;
	moved: Map<string, string>;
	aliasDirs: Map<string, AliasDir>;
	movedModules: TreeInfo['movedModules'];
	sharedDirectory: TreeInfo['sharedDirectory'];
	coreCollisionSkipped: TreeInfo['coreCollisionSkipped'];
} {
	const aliases =
		options.renameCoreCollisions === undefined ? new Map<string, string>() : MODULE_ALIASES;
	const moduleDirs = new Map<string, string[]>();
	for (const path of files) {
		if (!path.endsWith('.info')) continue;
		const legacy = baseOf(path).slice(0, -'.info'.length);
		if (!aliases.has(legacy)) continue;
		const dir = dirOf(path);
		moduleDirs.set(dir, [...(moduleDirs.get(dir) ?? []), legacy]);
	}
	const movedTo = new Map<string, string>();
	const moved = new Map<string, string>();
	const movedModules: TreeInfo['movedModules'] = [];
	const aliasDirs = new Map<string, AliasDir>();
	const sharedDirectory: TreeInfo['sharedDirectory'] = [];
	const coreCollisionSkipped: TreeInfo['coreCollisionSkipped'] = [];
	for (const [dir, legacyNames] of moduleDirs) {
		if (dir === '.') {
			coreCollisionSkipped.push({
				path: dir,
				modules: legacyNames,
				reason: 'module at the source root'
			});
			continue;
		}
		const named = legacyNames.includes(baseOf(dir)) ? baseOf(dir) : (legacyNames[0] as string);
		const alias = aliases.get(named) as string;
		const newDir = pathIn(dirOf(dir), alias);
		aliasDirs.set(newDir, { newDir, legacy: named, alias, modules: legacyNames });
		if (legacyNames.length > 1) {
			sharedDirectory.push({
				path: dir,
				modules: legacyNames,
				alias,
				aliasFrom: named === baseOf(dir) ? 'directory name' : 'first module'
			});
		}
		for (const legacy of legacyNames) {
			const target = aliases.get(legacy) as string;
			moved.set(legacy, target);
			movedModules.push({ from: legacy, module: target, path: newDir });
		}
		for (const relative of files) {
			if (!relative.startsWith(`${dir}/`)) continue;
			let rest = relative.slice(dir.length + 1);
			const entry = MOVED_ENTRY_EXTENSIONS.has(extOf(rest));
			if (!rest.includes('/') && entry) {
				for (const legacy of legacyNames) {
					if (rest.startsWith(`${legacy}.`)) {
						rest = (aliases.get(legacy) as string) + rest.slice(legacy.length);
						break;
					}
				}
			}
			movedTo.set(relative, `${newDir}/${rest}`);
		}
	}
	return { movedTo, moved, aliasDirs, movedModules, sharedDirectory, coreCollisionSkipped };
}

/** the `.info` facts of one file, or null for any other file */
function infoFacts(
	path: string,
	siblings: readonly string[],
	moved: Map<string, string>
): InfoFacts | null {
	if (!path.endsWith('.info')) return null;
	const name = baseOf(path).slice(0, -'.info'.length);
	return {
		name,
		hasYml: siblings.includes(`${name}.info.yml`),
		hasTheme: siblings.includes(`${name}.theme`),
		hasTemplate: siblings.includes('template.php'),
		exts: siblings.filter((file) => file.startsWith(`${name}.`)).map((file) => extOf(file)),
		moved: [...moved]
	};
}

/**
 * The `.info` stage and the copy with the hook wrapper: what one input file writes, in write order.
 * A `.info` without a `.info.yml` gets one beside it, and a theme gets its `.theme` copy first.
 */
function convertOutputs(
	path: string,
	source: string,
	file: Convert
): {
	outputs: { path: string; body: string }[];
	hookInfoWrapped: boolean;
	converted: TreeConverted | null;
} {
	let body = source;
	let hookInfoWrapped = false;
	if (HOOK_EXTENSIONS.has(extOf(path))) {
		const wrapped = rewriteHookInfo(source);
		if (wrapped !== source) {
			body = wrapped;
			hookInfoWrapped = true;
		}
	}
	const outputs = [{ path: file.target, body }];
	const info = file.info;
	if (info === null || info.hasYml) return { outputs, hookInfoWrapped, converted: null };

	const dir = dirOf(path);
	const parsed = parseInfoFormat(source);
	const type = kindOf(parsed, info.exts);
	const result = convertInfo(parsed, type, new Map(info.moved), info.name);
	if (type === 'theme' && !info.hasTheme && info.hasTemplate) {
		outputs.push({ path: pathIn(dir, `${info.name}.theme`), body: THEME_COPY });
	}
	outputs.push({ path: `${file.target}.yml`, body: toYaml(result.info) });
	const deps = result.info.get('dependencies');
	const converted: TreeConverted = {
		name: info.name,
		path: dir,
		type,
		dependencies: deps instanceof Map ? [...deps.values()].map(String) : [],
		dropped: result.dropped
	};
	return { outputs, hookInfoWrapped, converted };
}

/** the collision move of one module directory, applied to one file of it */
function aliasPass(
	rel: string,
	body: string,
	names: readonly string[]
): { body: string; renamed: CollisionRenamed[]; refused: CollisionRefused[] } {
	const one = (code: string): Map<string, string> => new Map([[rel, code]]);
	const collided = applyCollisions(one(body), names);
	let text = collided.changed.get(rel) ?? body;
	for (const pass of [aliasModuleLiterals, rowLoads, themeHooks, searchTypes]) {
		text = pass(one(text)).get(rel) ?? text;
	}
	return { body: text, renamed: collided.renamed, refused: collided.refused };
}

/**
 * The collision stage for one output path: each module directory that holds it runs the move, and a
 * path outside every module directory gets the caller rename.
 */
function collide(
	path: string,
	body: string,
	aliasDirs: readonly string[],
	names: readonly string[],
	renameCallers: boolean,
	forward: boolean
): { body: string; aliasPasses: AliasPass[]; callers: CallerPass | null } {
	let text = body;
	const aliasPasses: AliasPass[] = [];
	for (const dir of aliasDirs) {
		if (!path.startsWith(`${dir}/`)) continue;
		const pass = aliasPass(path.slice(dir.length + 1), text, names);
		aliasPasses.push({ dir, renamed: pass.renamed, refused: pass.refused });
		text = pass.body;
	}
	if (forward) {
		text = forwardCallers(new Map([[path, text]])).changed.get(path) ?? text;
	}
	let callers: CallerPass | null = null;
	if (aliasPasses.length === 0 && aliasDirs.length > 0 && renameCallers) {
		const pass = applyCollisions(new Map([[path, text]]), names, aliasDirs);
		text = pass.changed.get(path) ?? text;
		callers = { renamed: pass.renamed, refused: pass.refused };
	}
	return { body: text, aliasPasses, callers };
}

/** the YAML stage: duplicate keys, then the service drift of a `.services.yml` */
function yamlStage(path: string, source: string): { code: string; refused: TreeRefused[] } {
	const yaml = dedupeYamlKeys(source);
	let text = yaml.code;
	const refused: TreeRefused[] = yaml.refused.map((use) => ({ file: path, ...use }));
	if (path.endsWith('.services.yml')) {
		const services = rewriteServiceYaml(text);
		text = services.code;
		refused.push(...services.refused.map((use) => ({ file: path, ...use })));
	}
	return { code: text, refused };
}

/** the PHP rewrites that run before the parameter type rewrite, which needs the whole tree */
function syntaxPre(
	path: string,
	source: string,
	drupal7: boolean
): { code: string; refused: TreeRefused[] } {
	const syntax = rewriteSyntax(source, {
		requestTime: REQUEST_TIME,
		untypedParameters: ['form_state'],
		legacyCalls: drupal7
			? [...D7_ARRAY_CALLS, 'field_info_instance', 'field_info_instances']
			: ['entity_delete_multiple'],
		deprecations: {},
		// drupal 7 code ran on php 5 and 7, so its comparisons keep their answer
		numericComparisons: drupal7
	});
	let code = rewriteIncludes(syntax.code);
	code = rewriteDispatch(code);
	if (drupal7) code = rewriteDbSelect(code);
	if (drupal7) code = rewriteAddIndex(code);
	const service = rewriteServicePhp(code);
	code = service.code;
	const imports = rewriteImports(code);
	code = rewriteDisplayOptions(imports.code);
	const refused = [...syntax.refused, ...service.refused, ...imports.refused];
	return { code, refused: refused.map((use) => ({ file: path, ...use })) };
}

/** the syntax stage for one output path: the parameter type rewrite and the config export */
function syntaxStage(
	path: string,
	body: string,
	file: FileContext,
	index: ParameterIndex
): { body: string; changed: boolean; php: boolean; refused: TreeRefused[] } {
	const ext = extOf(path);
	if (ext === 'yml' || ext === 'yaml') {
		const yaml = yamlStage(path, body);
		return { body: yaml.code, changed: yaml.code !== body, php: false, refused: yaml.refused };
	}
	if (!SYNTAX_EXTENSIONS.has(ext)) return { body, changed: false, php: false, refused: [] };
	const pre = syntaxPre(path, body, file.drupal7);
	let code = rewriteParameterTypes(pre.code, index);
	const config = file.config.find(([at]) => at === path);
	if (config !== undefined && code.includes(CONFIG_MARK) && NAMESPACE.test(code)) {
		code = rewriteConfigExport(code, config[1]);
	}
	return { body: code, changed: code !== body, php: true, refused: pre.refused };
}

function toIndex(entries: [string, IndexEntry][]): ParameterIndex {
	return new Map(
		entries.map(([fqn, entry]) => [
			fqn,
			{ parents: entry.parents, methods: new Map(entry.methods) }
		])
	);
}

/** the entries a class's parent chain reaches, starting from the class itself */
function closure(start: string, index: ParameterIndex, into: Map<string, IndexEntry>): void {
	const queue = [start];
	while (queue.length > 0) {
		const name = queue.shift() as string;
		if (into.has(name)) continue;
		const entry = index.get(name);
		if (entry === undefined) continue;
		into.set(name, { parents: entry.parents, methods: [...entry.methods] });
		queue.push(...entry.parents);
	}
}

type OwnedSlot = { index: Map<string, IndexEntry>; config: [string, string][] };

const byKey = ([a]: [string, IndexEntry], [b]: [string, IndexEntry]): number =>
	a < b ? -1 : a > b ? 1 : 0;

/**
 * Reads the whole upload once and returns the facts every file's rewrite needs. Each file's
 * `FileContext` is the slice it uses, so a single file can be re-run from its stored slice.
 */
export function buildContext(
	input: ReadonlyMap<string, string>,
	options: TreeOptions = {}
): LoadContext {
	const files = sorted(input.keys());
	const plan = planMoves(files, options);
	const siblingsOf = new Map<string, string[]>();
	for (const path of files) {
		const dir = dirOf(path);
		siblingsOf.set(dir, [...(siblingsOf.get(dir) ?? []), baseOf(path)]);
	}
	const converts = new Map<string, Convert>();
	const finals = new Map<string, { body: string; owner: string }>();
	for (const path of files) {
		const source = input.get(path) as string;
		const file: Convert = {
			target: plan.movedTo.get(path) ?? path,
			info: infoFacts(path, siblingsOf.get(dirOf(path)) ?? [], plan.moved)
		};
		converts.set(path, file);
		for (const out of convertOutputs(path, source, file).outputs) {
			finals.set(out.path, { body: out.body, owner: path });
		}
	}

	const aliasDirs = [...plan.aliasDirs.values()];
	const newDirs = aliasDirs.map((alias) => alias.newDir);
	const rowNames: string[] = [];
	for (const alias of aliasDirs) {
		for (const legacy of alias.modules) {
			for (const row of options.renameCoreCollisions?.get(legacy) ?? []) {
				if (row.kind === 'function' && row.name !== '') rowNames.push(row.name);
			}
		}
	}
	const stageA = new Map([...finals].map(([path, out]) => [path, out.body]));
	let declared: string[] = [];
	for (const alias of aliasDirs) {
		declared = [...declared, ...declaredNames(subtree(stageA, alias.newDir), alias.modules)];
	}
	const names = [...new Set([...rowNames, ...declared])];
	const keys = sorted(finals.keys());
	const era = extensionEra(new Map(keys.map((key) => [key, finals.get(key)?.body ?? ''])));
	const renaming = options.renameCoreCollisions !== undefined;
	const forwards = (path: string): boolean =>
		renaming && era.drupal7(path) && !newDirs.some((dir) => path.startsWith(`${dir}/`));

	const pre = new Map<string, string>();
	for (const key of keys) {
		if (!SYNTAX_EXTENSIONS.has(extOf(key))) continue;
		const source = finals.get(key)?.body as string;
		if (era.passthrough(key)) {
			pre.set(key, source);
			continue;
		}
		const body = collide(
			key,
			source,
			newDirs,
			names,
			era.of(key) !== false,
			forwards(key)
		).body;
		pre.set(key, syntaxPre(key, body, era.drupal7(key)).code);
	}
	const index = parameterTypeIndex(pre.values());

	const schemas = new Map<string, string>();
	const stems = new Map<string, string>();
	for (const key of keys) {
		const body = finals.get(key)?.body as string;
		const match = /^(.*\/)?config\/schema\/[^/]+\.yml$/.exec(key);
		if (match !== null) {
			const at = match[1] ?? '';
			schemas.set(at, `${schemas.get(at) ?? ''}${body}\n`);
		}
		const base = baseOf(key);
		if (base.endsWith('.info.yml')) {
			const stem = base.slice(0, -'.info.yml'.length);
			if (!stems.has(stem)) stems.set(stem, dirOf(key));
		}
	}

	const owned = new Map<string, OwnedSlot>();
	for (const path of files) owned.set(path, { index: new Map(), config: [] });
	for (const key of keys) {
		const owner = finals.get(key)?.owner as string;
		const slot = owned.get(owner) as OwnedSlot;
		const code = pre.get(key);
		if (code === undefined) continue;
		for (const fqn of indexParameterTypes(code).keys()) closure(fqn, index, slot.index);
		const namespace = NAMESPACE.exec(code);
		if (!code.includes(CONFIG_MARK) || namespace === null) continue;
		const dir = stems.get(namespace[1] as string);
		if (dir === undefined) continue;
		slot.config.push([key, schemas.get(dir === '.' ? '' : `${dir}/`) ?? '']);
	}

	return {
		version: LOAD_VERSION,
		files: Object.fromEntries(
			files.map((path): [string, FileContext] => {
				const file = converts.get(path) as Convert;
				const slot = owned.get(path) as OwnedSlot;
				return [
					path,
					{
						target: file.target,
						drupal7: era.drupal7(file.target),
						callers: era.of(file.target) !== false,
						forward: forwards(file.target),
						passthrough: era.passthrough(file.target),
						names,
						aliasDirs: newDirs,
						info: file.info,
						index: [...slot.index].sort(byKey),
						config: slot.config
					}
				];
			})
		),
		owners: Object.fromEntries([...finals].map(([path, out]) => [path, out.owner])),
		aliasDirs,
		movedModules: plan.movedModules,
		sharedDirectory: plan.sharedDirectory,
		coreCollisionSkipped: plan.coreCollisionSkipped
	};
}

/**
 * Rewrites one original file into the files it writes, using only its source and its slice of the
 * build context. The output paths can differ from `path` (a moved file, a generated `.info.yml`).
 */
export function rewriteFile(path: string, source: string, file: FileContext): FileRewrite {
	if (file.passthrough) {
		const output: FileOutput = {
			path,
			body: source,
			aliasPasses: [],
			callers: null,
			changed: false,
			php: SYNTAX_EXTENSIONS.has(extOf(path)),
			refused: []
		};
		return { outputs: [output], hookInfoWrapped: false, converted: null };
	}
	if (!needsRewrite(path, file)) {
		const output: FileOutput = {
			path,
			body: source,
			aliasPasses: [],
			callers: null,
			changed: false,
			php: false,
			refused: []
		};
		return { outputs: [output], hookInfoWrapped: false, converted: null };
	}
	return rewriteFileFully(path, source, file);
}

/**
 * `rewriteFile()` without the skip check. Kept for the test that holds the skip check to the full
 * pipeline; the loader and the tree rewrite call `rewriteFile()`.
 *
 * @internal
 */
export function rewriteFileFully(path: string, source: string, file: FileContext): FileRewrite {
	const convert = convertOutputs(path, source, file);
	const index = toIndex(file.index);
	const outputs = convert.outputs.map((out): FileOutput => {
		const collided = collide(
			out.path,
			out.body,
			file.aliasDirs,
			file.names,
			file.callers,
			file.forward
		);
		const syntax = syntaxStage(out.path, collided.body, file, index);
		return {
			path: out.path,
			body: syntax.body,
			aliasPasses: collided.aliasPasses,
			callers: collided.callers,
			changed: syntax.changed,
			php: syntax.php,
			refused: syntax.refused
		};
	});
	return { outputs, hookInfoWrapped: convert.hookInfoWrapped, converted: convert.converted };
}

/** what PHP should see for a loaded upload: every path, and the bytes at each */
export type Loader = {
	paths(): string[];
	read(path: string): string;
};

/** builds the loader for a module's original files; `read` throws for a path it does not hold */
export function createLoader(
	files: ReadonlyMap<string, string>,
	options: TreeOptions = {}
): Loader {
	const originals = new Map(files);
	const context = buildContext(originals, options);
	return {
		paths: () => Object.keys(context.owners).sort(),
		read(path) {
			if (!Object.hasOwn(context.owners, path)) throw new Error(`no file at ${path}`);
			const owner = context.owners[path] as string;
			const rewrite = rewriteFile(
				owner,
				originals.get(owner) as string,
				context.files[owner] as FileContext
			);
			const out = rewrite.outputs.find((output) => output.path === path);
			return out?.body as string;
		}
	};
}

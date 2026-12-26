/**
 * Rewrites a whole tree of Drupal 7 to 10 extensions the way anachron's two CLIs do, in one call.
 *
 * `rewriteTree()` runs the `.info` conversion of `bin/convert-info.php` first, then the source
 * rewrite of `bin/rewrite-syntax.php` over its output. The first stage writes the `.info.yml`
 * beside each `.info` file that has none, writes a `NAME.theme` that requires `template.php` for a theme
 * that needs one, and wraps the `hook_hook_info` implementations. The second stage runs the PHP
 * rewriters, the YAML rewriters and the parameter type rewrite over the tree. A file is a map
 * entry of its path to its bytes, read as latin1 so each character is one byte, as PHP reads it.
 *
 * With `options.renameCoreCollisions`, the first stage also runs the collision move of
 * `convert-info.php --rename-core-collisions`: an aliased module moves to its alias directory and
 * its core-colliding functions are renamed. The collision lists are the `function` rows of
 * `ts/core-collisions.ts`. `tests/ts/rewrite-tree.test.ts` and `tests/ts/collision-ingest.test.ts`
 * hold the output to the two CLIs file by file.
 *
 * @module
 */
import { dedupeYamlKeys } from './yaml-duplicates.js';
import {
	aliasModuleLiterals,
	applyCollisions,
	declaredNames,
	MODULE_ALIASES,
	rowLoads,
	searchTypes,
	themeHooks
} from './collision-ingest.js';
import type { CollisionRefused, CollisionRenamed } from './collisions.js';
import type { Collision } from './core-collisions.js';
import { rewriteConfigExport } from './legacy-config-export.js';
import { rewriteAddIndex } from './legacy-add-index.js';
import { rewriteDbSelect } from './legacy-db-select.js';
import { rewriteDispatch } from './legacy-dispatch.js';
import { rewriteDisplayOptions } from './legacy-display.js';
import { rewriteHookInfo } from './legacy-hook-info.js';
import { rewriteImports } from './legacy-import.js';
import { rewriteIncludes } from './legacy-include.js';
import { parseInfoFormat } from './drupal-info-format.js';
import { convertInfo, kindOf, toYaml } from './legacy-info-converter.js';
import { parameterTypeIndex, rewriteParameterTypes } from './parameter-type.js';
import { rewriteServicePhp, rewriteServiceYaml } from './service-drift.js';
import { D7_ARRAY_CALLS, rewriteSyntax } from './syntax-rewriter.js';

/** a use that stayed as written, with the file it is in */
export type TreeRefused = { file: string; line: number; reason: string };

/** one dependency list entry of a converted extension */
export type TreeConverted = {
	name: string;
	path: string;
	type: string;
	dependencies: string[];
	dropped: string[];
};

/** the `--rename-core-collisions` flag: the collision rows of each Drupal 7 module, by machine name */
export type TreeOptions = { renameCoreCollisions?: ReadonlyMap<string, readonly Collision[]> };

/** the `.info` stage's answer, in the shape of `convert-info.php`'s JSON */
export type TreeInfo = {
	files: number;
	hookInfoWrapped: string[];
	converted: TreeConverted[];
	movedModules: { from: string; module: string; path: string }[];
	sharedDirectory: { path: string; modules: string[]; alias: string; aliasFrom: string }[];
	coreCollisions: {
		module: string;
		from: string;
		path: string;
		renamed: CollisionRenamed[];
		refused: CollisionRefused[];
	}[];
	coreCollisionCallers: { renamed: number; refused: CollisionRefused[] };
	coreCollisionSkipped: { path: string; modules: string[]; reason: string }[];
};

/** what the two stages did, in the shape of the CLIs' JSON */
export type TreeReport = {
	info: TreeInfo;
	syntax: { files: number; php: number; changed: string[]; refused: TreeRefused[] };
};

/** the rewritten tree and the report */
export type TreeResult = { files: Map<string, string>; report: TreeReport };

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
const REQUEST_TIME = '\\anachron_request_time()';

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

/** the files under a directory, keyed by their path inside it */
function subtree(files: ReadonlyMap<string, string>, dir: string): Map<string, string> {
	const prefix = `${dir}/`;
	const out = new Map<string, string>();
	for (const [path, body] of files) {
		if (path.startsWith(prefix)) out.set(path.slice(prefix.length), body);
	}
	return out;
}

/** writes the changed files of a directory back into the tree */
function setAll(out: Map<string, string>, dir: string, changed: ReadonlyMap<string, string>): void {
	for (const [path, body] of changed) out.set(dir === '' ? path : `${dir}/${path}`, body);
}

/**
 * The `.info` stage of convert-info.php: the moves of the collision move, the copy with the hook
 * wrapper, the `.info.yml` beside each `.info` and the `.theme` copy, then the rename of the
 * colliding functions. The moved files take their alias paths; the `.theme` copy keeps the
 * directory it was given, as the PHP does.
 */
export function convertTree(
	input: ReadonlyMap<string, string>,
	options: TreeOptions = {}
): { files: Map<string, string>; info: TreeInfo } {
	const files = sorted(input.keys());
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
	const aliasDirs = new Map<string, { legacy: string; alias: string; modules: string[] }>();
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
		aliasDirs.set(newDir, { legacy: named, alias, modules: legacyNames });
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

	const rowNames: string[] = [];
	for (const alias of aliasDirs.values()) {
		for (const legacy of alias.modules) {
			for (const row of options.renameCoreCollisions?.get(legacy) ?? []) {
				if (row.kind === 'function' && row.name !== '') rowNames.push(row.name);
			}
		}
	}

	const byDir = new Map<string, string[]>();
	for (const path of files) {
		const dir = dirOf(path);
		byDir.set(dir, [...(byDir.get(dir) ?? []), baseOf(path)]);
	}
	const out = new Map<string, string>();
	const hookInfoWrapped: string[] = [];
	const converted: TreeConverted[] = [];
	for (const path of files) {
		const source = input.get(path) as string;
		const target = movedTo.get(path) ?? path;
		let body = source;
		if (HOOK_EXTENSIONS.has(extOf(path))) {
			const wrapped = rewriteHookInfo(source);
			if (wrapped !== source) {
				body = wrapped;
				hookInfoWrapped.push(path);
			}
		}
		out.set(target, body);
		if (!path.endsWith('.info')) continue;
		const dir = dirOf(path);
		const siblings = byDir.get(dir) ?? [];
		const name = baseOf(path).slice(0, -'.info'.length);
		if (siblings.includes(`${name}.info.yml`)) continue;

		const info = parseInfoFormat(source);
		const extensions = siblings
			.filter((file) => file.startsWith(`${name}.`))
			.map((file) => extOf(file));
		const type = kindOf(info, extensions);
		const result = convertInfo(info, type, moved, name);
		if (
			type === 'theme' &&
			!siblings.includes(`${name}.theme`) &&
			siblings.includes('template.php')
		) {
			// a module may include template.php itself, so the theme file loads it once
			out.set(
				pathIn(dir, `${name}.theme`),
				"<?php\n\nrequire_once __DIR__ . '/template.php';\n"
			);
		}
		out.set(`${target}.yml`, toYaml(result.info));
		const deps = result.info.get('dependencies');
		converted.push({
			name,
			path: dir,
			type,
			dependencies: deps instanceof Map ? [...deps.values()].map(String) : [],
			dropped: result.dropped
		});
	}

	let declared: string[] = [];
	for (const [newDir, alias] of aliasDirs) {
		declared = [...declared, ...declaredNames(subtree(out, newDir), alias.modules)];
	}
	const names = [...new Set([...rowNames, ...declared])];

	const coreCollisions: TreeInfo['coreCollisions'] = [];
	for (const [newDir, alias] of aliasDirs) {
		const applied = applyCollisions(subtree(out, newDir), names);
		setAll(out, newDir, applied.changed);
		setAll(out, newDir, aliasModuleLiterals(subtree(out, newDir)));
		setAll(out, newDir, rowLoads(subtree(out, newDir)));
		setAll(out, newDir, themeHooks(subtree(out, newDir)));
		setAll(out, newDir, searchTypes(subtree(out, newDir)));
		coreCollisions.push({
			module: alias.alias,
			from: alias.legacy,
			path: newDir,
			renamed: applied.renamed,
			refused: applied.refused
		});
	}
	let coreCollisionCallers: TreeInfo['coreCollisionCallers'] = { renamed: 0, refused: [] };
	if (aliasDirs.size > 0) {
		const pass = applyCollisions(out, names, [...aliasDirs.keys()]);
		setAll(out, '', pass.changed);
		coreCollisionCallers = { renamed: pass.renamed.length, refused: pass.refused };
	}

	return {
		files: out,
		info: {
			files: files.length,
			hookInfoWrapped,
			converted,
			movedModules,
			sharedDirectory,
			coreCollisions,
			coreCollisionCallers,
			coreCollisionSkipped
		}
	};
}

/** the source rewrite of rewrite-syntax.php over every file of a tree */
function syntaxStage(input: ReadonlyMap<string, string>): {
	files: Map<string, string>;
	report: TreeReport['syntax'];
} {
	const files = sorted(input.keys());
	const drupal7 = files.some((path) => path.endsWith('.info'));
	const out = new Map<string, string>();
	const pending = new Map<string, string>();
	const sources = new Map<string, string>();
	const refused: TreeRefused[] = [];
	const changed: string[] = [];
	let php = 0;
	for (const path of files) {
		const source = input.get(path) as string;
		const ext = extOf(path);
		if (ext === 'yml' || ext === 'yaml') {
			const yaml = dedupeYamlKeys(source);
			let text = yaml.code;
			refused.push(...yaml.refused.map((use) => ({ file: path, ...use })));
			if (path.endsWith('.services.yml')) {
				const services = rewriteServiceYaml(text);
				text = services.code;
				refused.push(...services.refused.map((use) => ({ file: path, ...use })));
			}
			if (text !== source) changed.push(path);
			out.set(path, text);
			continue;
		}
		if (!SYNTAX_EXTENSIONS.has(ext)) {
			out.set(path, source);
			continue;
		}
		php++;
		const syntax = rewriteSyntax(source, {
			requestTime: REQUEST_TIME,
			untypedParameters: ['form_state'],
			legacyCalls: drupal7
				? [...D7_ARRAY_CALLS, 'field_info_instance', 'field_info_instances']
				: ['entity_delete_multiple'],
			deprecations: {}
		});
		let code = rewriteIncludes(syntax.code);
		code = rewriteDispatch(code);
		code = rewriteDbSelect(code);
		if (drupal7) code = rewriteAddIndex(code);
		const service = rewriteServicePhp(code);
		code = service.code;
		const imports = rewriteImports(code);
		code = rewriteDisplayOptions(imports.code);
		const fileRefused = [...syntax.refused, ...service.refused, ...imports.refused];
		refused.push(...fileRefused.map((use) => ({ file: path, ...use })));
		sources.set(path, source);
		pending.set(path, code);
	}

	const tree = parameterTypeIndex(pending.values());
	const schemas = new Map<string, string>();
	for (const path of files) {
		const match = /^(.*\/)?config\/schema\/[^/]+\.yml$/.exec(path);
		if (match === null) continue;
		const key = match[1] ?? '';
		schemas.set(key, `${schemas.get(key) ?? ''}${input.get(path) as string}\n`);
	}
	for (const [path, before] of pending) {
		let code = rewriteParameterTypes(before, tree);
		const declared = /(?:^|(?<=\n))namespace Drupal\\([a-z0-9_]+)\\/.exec(code);
		if (code.includes('@ConfigEntityType(') && declared !== null) {
			const info = files.find((file) => baseOf(file) === `${declared[1]}.info.yml`);
			if (info !== undefined) {
				const dir = dirOf(info);
				code = rewriteConfigExport(code, schemas.get(dir === '.' ? '' : `${dir}/`) ?? '');
			}
		}
		if (code !== sources.get(path)) changed.push(path);
		out.set(path, code);
	}
	return {
		files: out,
		report: { files: files.length, php, changed: changed.sort(), refused }
	};
}

/** runs the `.info` stage, then the syntax stage over its output */
export function rewriteTree(
	input: ReadonlyMap<string, string>,
	options: TreeOptions = {}
): TreeResult {
	const info = convertTree(input, options);
	const syntax = syntaxStage(info.files);
	return { files: syntax.files, report: { info: info.info, syntax: syntax.report } };
}

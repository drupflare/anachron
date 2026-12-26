/**
 * The one call a host needs to bring extension code onto the core its `composer.lock` names:
 * `rewriteTree()` with the core collision rows worked out, then the return types, then the settings
 * the result needs.
 *
 * @module
 */
import { MODULE_ALIASES } from './collision-ingest.js';
import { coreCollisions, type Collision } from './core-collisions.js';
import { extensionEra, type ExtensionEra } from './extension-era.js';
import {
	addReturnTypes,
	emptyReport,
	type ModuleSource,
	type ReturnTypeReport
} from './return-types.js';
import { rewriteTree, type TreeReport } from './rewrite-tree.js';

export type AdaptOptions = {
	/** the target's `composer.lock` text; the call throws when its `drupal/core` is not supported */
	composerLock?: string;
};

export type Adapted = {
	files: Map<string, string>;
	/** the `drupal/core` version of the lock, or null without a lock */
	core: string | null;
	/** `$settings` keys the site must set to `true` for this code */
	switches: string[];
	report: TreeReport & { returnTypes: ReturnTypeReport };
};

const PHP = /\.(php|module|inc|install|theme|engine|profile)$/;
const PREFIX = 'modules/';
// the core anachron's tables and shims are built and tested against
const SUPPORTED = /^(11\.([3-9]|[1-9]\d)|12)\./;

function targetCore(lock: string): string {
	const parsed = JSON.parse(lock) as { packages?: { name: string; version: string }[] };
	const version = parsed.packages?.find((pkg) => pkg.name === 'drupal/core')?.version;
	if (version === undefined) throw new Error('the composer.lock names no drupal/core');
	if (!SUPPORTED.test(version)) {
		throw new Error(`anachron supports drupal/core ^11.3 || ^12, not ${version}`);
	}
	return version;
}

/** the collision rows of each directory that holds a module core's names collide with */
function collisionRows(input: ReadonlyMap<string, string>): Map<string, Collision[]> {
	const dirs = new Map<string, string[]>();
	for (const path of input.keys()) {
		const found = /^(.*)\/([^/]+)\.info$/.exec(path);
		if (found === null) continue;
		const [, dir, name] = found as unknown as [string, string, string];
		dirs.set(dir, [...(dirs.get(dir) ?? []), name]);
	}
	const rows = new Map<string, Collision[]>();
	for (const [dir, modules] of dirs) {
		if (!modules.some((name) => MODULE_ALIASES.has(name))) continue;
		const under = new Map([...input].filter(([path]) => path.startsWith(`${dir}/`)));
		const found = coreCollisions(under);
		for (const name of modules) rows.set(name, found);
	}
	return rows;
}

/** whether a `core_version_requirement` lets Drupal 11 enable the extension */
function admitsEleven(info: string): boolean {
	const line = /^core_version_requirement:\s*['"]?([^'"#\n]+)/m.exec(info)?.[1];
	return (line ?? '').split('||').some((range) => {
		const found = /^\s*(\^|~|>=?)?\s*(\d+)/.exec(range);
		if (found === null) return false;
		const major = Number(found[2]);
		return found[1]?.startsWith('>') ? major <= 11 && !range.includes('<') : major === 11;
	});
}

function switchesFor(input: ReadonlyMap<string, string>, report: TreeReport): string[] {
	const drupal7 = report.info.converted.length > 0;
	const older = [...input].some(
		([path, body]) =>
			path.endsWith('.info.yml') && !input.has(path.slice(0, -4)) && !admitsEleven(body)
	);
	return [
		...(drupal7 || older ? ['anachron_ignore_core_requirement'] : []),
		...(drupal7 ? ['anachron_legacy_field_access'] : [])
	];
}

function addTypes(files: Map<string, string>, passthrough: ExtensionEra): ReturnTypeReport {
	const report = emptyReport();
	// the pass reads paths under modules/, themes/ or profiles/, and this tree can be rooted anywhere
	const sources: ModuleSource[] = [];
	// a passthrough extension is indexed as a parent but never rewritten
	const held: ModuleSource[] = [];
	for (const [path, source] of files) {
		if (!PHP.test(path)) continue;
		const entry = { path: PREFIX + path, source };
		(passthrough.passthrough(path) ? held : sources).push(entry);
	}
	for (const { path, source } of addReturnTypes(sources, report, () => held)) {
		files.set(path.slice(PREFIX.length), source);
	}
	report.byPath = Object.fromEntries(
		Object.entries(report.byPath).map(([path, n]) => [path.slice(PREFIX.length), n])
	);
	for (const refusal of report.refused) refusal.path = refusal.path.slice(PREFIX.length);
	return report;
}

/**
 * Brings the modules, themes and profiles of any Drupal 7 to 12 site onto the shipped core. Give
 * every file of the extensions, one string each, and no core or vendor files. The input is not
 * changed.
 */
export function adaptTree(input: ReadonlyMap<string, string>, options: AdaptOptions = {}): Adapted {
	const core = options.composerLock === undefined ? null : targetCore(options.composerLock);
	const { files, report } = rewriteTree(input, { renameCoreCollisions: collisionRows(input) });
	const returnTypes = addTypes(files, extensionEra(input));
	return {
		files,
		core,
		switches: switchesFor(input, report),
		report: { ...report, returnTypes }
	};
}

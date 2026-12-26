import { spawnSync } from 'node:child_process';
import { join, resolve } from 'node:path';
import { describe, expect, it } from 'bun:test';
import {
	aliasModuleLiterals,
	applyCollisions,
	declaredNames,
	FORWARDED,
	forwardCallers,
	MODULE_ALIASES,
	rowLoads,
	searchTypes,
	themeHooks
} from '../../ts/collision-ingest';
import { HOOK_DISPATCHERS } from '../../ts/collisions';
import { createLoader } from '../../ts/load';
import type { Collision } from '../../ts/core-collisions';
import { rewriteTree, type TreeReport } from '../../ts/rewrite-tree';
import {
	type CollisionCase,
	type CollisionGoldens,
	type CollisionRow,
	phpCases,
	phpPipeline
} from '../../scripts/gen/collision-ingest/goldens';
import { readTree } from '../../scripts/gen/rewrite-tree/goldens';
import expected from '../fixtures/collision-ingest/expected.json';
import treeExpected from '../fixtures/collision-ingest/tree/expected.json';
import cases from '../fixtures/collision-ingest/cases.json';
import collisionFile from '../fixtures/collision-ingest/tree/collisions.json';

/**
 * The collision move of `bin/convert-info.php --rename-core-collisions`, held to the PHP ingest.
 *
 * `tests/fixtures/collision-ingest/expected.json` is what `CollisionIngest` answers for each case in
 * `cases.json`. `tests/fixtures/collision-ingest/tree/` is a Drupal 7 tree with a shared views
 * directory, a nested module, a root copy of link and a theme; its `expected/` files and
 * `expected.json` are what the two CLIs write for it. All are recorded by
 * `scripts/gen/collision-ingest/goldens.ts`. The PHP drift checks skip when `php` is absent.
 */

const TREE = resolve(import.meta.dirname, '..', 'fixtures', 'collision-ingest', 'tree');
const SOURCE = join(TREE, 'source');
const recordedFiles = readTree(join(TREE, 'expected'));
const havePhp = spawnSync('php', ['-v']).status === 0;

const caseList = cases as unknown as CollisionCase[];
const collisionRows = collisionFile as unknown as Record<string, CollisionRow[]>;
const rows = new Map(
	Object.entries(collisionRows).map(([legacy, list]) => [legacy, list as Collision[]])
);

/** the cases run the way the PHP driver runs them: declared, apply, then the literal pass */
function runCase(c: CollisionCase): unknown {
	const files = new Map(Object.entries(c.files));
	const declared = declaredNames(files, c.legacy);
	const applied = applyCollisions(files, c.names, c.skip ?? []);
	for (const [path, body] of applied.changed) files.set(path, body);
	for (const [path, body] of aliasModuleLiterals(files)) files.set(path, body);
	for (const [path, body] of rowLoads(files)) files.set(path, body);
	for (const [path, body] of themeHooks(files)) files.set(path, body);
	for (const [path, body] of searchTypes(files)) files.set(path, body);
	return {
		name: c.name,
		declared,
		renamed: applied.renamed,
		refused: applied.refused,
		files: Object.fromEntries([...files].sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0)))
	};
}

const recorded = expected as unknown as CollisionGoldens;

describe('the collision move against the PHP ingest, case by case', () => {
	it('keeps the alias table and the dispatcher list of ModuleAliases', () => {
		expect(Object.fromEntries(MODULE_ALIASES)).toEqual(recorded.aliases);
		expect([...HOOK_DISPATCHERS]).toEqual(recorded.dispatchers);
	});

	it('keeps the forwarded names of CollisionIngest', () => {
		expect([...FORWARDED]).toEqual(recorded.forwarded);
	});

	for (const [index, c] of caseList.entries()) {
		it(c.name, () => {
			expect(runCase(c)).toEqual(recorded.cases[index]);
		});
	}
});

describe('the whole collision move against the two CLIs', () => {
	const result = rewriteTree(readTree(SOURCE), { renameCoreCollisions: rows });

	it('writes the same files, byte for byte', () => {
		expect([...result.files.keys()].sort()).toEqual([...recordedFiles.keys()].sort());
		for (const [path, body] of recordedFiles) {
			expect(result.files.get(path), path).toBe(body);
		}
	});

	it('reports what the CLIs report', () => {
		expect(result.report).toEqual(treeExpected as unknown as TreeReport);
	});

	it('moves the shared views directory once, under its directory name', () => {
		expect(result.report.info.sharedDirectory).toEqual([
			{
				path: 'profiles/demo/modules/contrib/views',
				modules: ['views', 'views_ui'],
				alias: 'anachron_views',
				aliasFrom: 'directory name'
			}
		]);
	});

	it('keeps the names of a module nested inside a moved directory', () => {
		expect(
			result.files.get(
				'profiles/demo/modules/contrib/anachron_views/views_nested/views_nested.module'
			)
		).toContain('function views_nested_helper()');
	});
});

describe.skipIf(!havePhp)('the recorded collision answers against the PHP ingest', () => {
	it('are what the PHP ingest answers now, case by case', () => {
		expect(phpCases(caseList)).toEqual(recorded);
	});

	it('are what the two CLIs write now', () => {
		const run = phpPipeline(SOURCE, collisionRows);
		expect(run.report).toEqual(treeExpected as unknown as TreeReport);
		expect(run.files).toEqual(recordedFiles);
	});
});

describe('the forwarders of a Drupal 7 caller outside every alias directory', () => {
	const call = '<?php\nfunction callers_render() {\n\tviews_get_current_view();\n}\n';
	const renaming = { renameCoreCollisions: new Map() };

	it('rewrites a Drupal 7 caller package uploaded alone', () => {
		const loader = createLoader(
			new Map([
				['callers/callers.info', 'name = Callers\ncore = 7.x\nfiles[] = callers.module\n'],
				['callers/callers.module', call]
			]),
			renaming
		);
		expect(loader.read('callers/callers.module')).toBe(
			call.replace('views_get_current_view', 'anachron_via_views_get_current_view')
		);
	});

	it('leaves a Drupal 10 package alone', () => {
		const loader = createLoader(
			new Map([
				['d10/d10.info.yml', 'name: D10\ntype: module\ncore_version_requirement: ^10.2\n'],
				['d10/d10.module', call]
			]),
			renaming
		);
		expect(loader.read('d10/d10.module')).toBe(call);
	});

	it('routes a call and an exact string, and leaves a declaration as written', () => {
		const code =
			"<?php\nfunction views_install() {}\nviews_install();\n$f = 'views_install';\n";
		const out = forwardCallers(new Map([['m.module', code]]));
		expect(out.changed.get('m.module')).toBe(
			"<?php\nfunction views_install() {}\nanachron_via_views_install();\n$f = 'anachron_via_views_install';\n"
		);
		expect(out.renamed.map((row) => row.kind)).toEqual(['call', 'string']);
	});
});

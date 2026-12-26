import { spawnSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { describe, expect, it } from 'bun:test';
import { phpPipeline } from '../../scripts/gen/collision-ingest/goldens';
import { phpRun, readTree, type TreeGolden } from '../../scripts/gen/rewrite-tree/goldens';
import { rewriteTree } from '../../ts/rewrite-tree';
import expected from '../fixtures/rewrite-tree/expected.json';

/**
 * The whole-tree rewrite, held to the two CLIs it replaces: `bin/convert-info.php`, then
 * `bin/rewrite-syntax.php` over its output.
 *
 * `tests/fixtures/rewrite-tree/expected/` holds every file the PHP run wrote and `expected.json`
 * holds the two reports, both recorded by `scripts/gen/rewrite-tree/goldens.ts`. The TypeScript
 * entry has to write the same bytes and report the same fields. The check against PHP skips when
 * `php` is absent.
 */

const FIXTURES = resolve(import.meta.dirname, '..', 'fixtures', 'rewrite-tree');
const SOURCE = join(FIXTURES, 'source');
const recordedFiles = readTree(join(FIXTURES, 'expected'));
const havePhp = spawnSync('php', ['-v']).status === 0;

describe('the TypeScript tree rewrite against the recorded CLI answers', () => {
	const result = rewriteTree(readTree(SOURCE));

	it('writes the same files, byte for byte', () => {
		expect([...result.files.keys()].sort()).toEqual([...recordedFiles.keys()].sort());
		for (const [path, body] of recordedFiles) {
			expect(result.files.get(path), path).toBe(body);
		}
	});

	it('reports what the CLIs report', () => {
		expect(result.report).toEqual(expected as unknown as TreeGolden);
	});

	it('renames entity_delete_multiple only in a tree with no .info file', () => {
		const code = '<?php\nfunction f() {\n\treturn entity_delete_multiple("x", []);\n}\n';
		const drupal8 = rewriteTree(new Map([['m/m.module', code]]));
		const drupal7 = rewriteTree(
			new Map([
				['m/m.module', code],
				['m/m.info', 'name = M\n']
			])
		);
		expect(drupal8.files.get('m/m.module')).toContain('legacy_entity_delete_multiple(');
		expect(drupal7.files.get('m/m.module')).toContain('return entity_delete_multiple(');
	});

	it('converts the Drupal 7 module and rewrites the two PHP files', () => {
		expect(result.report.info.converted.map((c) => c.name)).toEqual(['legacy_mod']);
		expect(result.report.syntax.php).toBe(2);
	});
});

describe.skipIf(!havePhp)('the recorded answers against the PHP CLIs', () => {
	it('are what the CLIs write now', () => {
		const run = phpRun(SOURCE);
		expect(run.report).toEqual(expected as unknown as TreeGolden);
		expect(run.files).toEqual(recordedFiles);
	});
});

/** one Drupal 7, 8, 10 and 11 module each, as a tree of files */
const MIXED_MODULES: Record<string, Record<string, string>> = {
	d7mod: {
		'd7mod/d7mod.info': 'name = D7 Mod\ncore = 7.x\n',
		'd7mod/d7mod.module':
			'<?php\n\nfunction d7mod_run($a) {\n\treturn array_filter($a);\n}\n\nfunction d7mod_del() {\n\treturn entity_delete_multiple("x", []);\n}\n\nfunction d7mod_rows() {\n\treturn Database::getConnection()->select("t", "t")->execute();\n}\n'
	},
	d8mod: {
		'd8mod/d8mod.info.yml':
			'name: D8 Mod\ntype: module\ncore_version_requirement: ^8 || ^9 || ^10 || ^11\n',
		'd8mod/d8mod.module':
			'<?php\n\nfunction d8mod_del() {\n\treturn entity_delete_multiple("x", []);\n}\n'
	},
	d10mod: {
		'd10mod/d10mod.info.yml':
			'name: D10 Mod\ntype: module\ncore_version_requirement: ^10 || ^11\n',
		'd10mod/d10mod.module':
			'<?php\n\nfunction d10mod_del() {\n\treturn entity_delete_multiple("x", []);\n}\n'
	},
	d11mod: {
		'd11mod/d11mod.info.yml': 'name: D11 Mod\ntype: module\ncore_version_requirement: ^11\n',
		'd11mod/d11mod.module':
			'<?php\n\nfunction d11mod_run($a) {\n\treturn array_filter($a);\n}\n\nfunction d11mod_rows() {\n\treturn Database::getConnection()->select("t", "t")->execute();\n}\n'
	}
};

const MIXED = new Map(Object.values(MIXED_MODULES).flatMap((files) => Object.entries(files)));

function writeTree(files: ReadonlyMap<string, string>): string {
	const dir = mkdtempSync(join(tmpdir(), 'anachron-mixed-'));
	for (const [path, body] of files) {
		mkdirSync(join(dir, dirname(path)), { recursive: true });
		writeFileSync(join(dir, path), body);
	}
	return dir;
}

describe('a tree that mixes Drupal 7, 8, 10 and 11 extensions', () => {
	const mixed = rewriteTree(MIXED);

	it('rewrites each module as it does alone', () => {
		for (const files of Object.values(MIXED_MODULES)) {
			const alone = rewriteTree(new Map(Object.entries(files)));
			for (const [path, body] of alone.files) {
				expect(mixed.files.get(path), path).toBe(body);
			}
		}
	});

	it('leaves the Drupal 11 module as written and rewrites the Drupal 10 or 11 one', () => {
		expect(mixed.files.get('d11mod/d11mod.module')).toBe(
			MIXED.get('d11mod/d11mod.module') as string
		);
		expect(mixed.files.get('d10mod/d10mod.module')).toContain('legacy_entity_delete_multiple(');
	});

	it('applies the Drupal 7 rewrites to the Drupal 7 module only', () => {
		expect(mixed.files.get('d7mod/d7mod.module')).toContain('legacy_array_filter(');
		expect(mixed.files.get('d7mod/d7mod.module')).toContain('return entity_delete_multiple(');
		expect(mixed.files.get('d8mod/d8mod.module')).toContain('legacy_entity_delete_multiple(');
		expect(mixed.files.get('d11mod/d11mod.module')).toContain('return array_filter(');
		expect(mixed.files.get('d7mod/d7mod.module')).toContain('return db_select(');
		expect(mixed.files.get('d11mod/d11mod.module')).toContain(
			'Database::getConnection()->select('
		);
	});

	it.skipIf(!havePhp)('writes what the PHP CLIs write for the same tree', () => {
		const dir = writeTree(MIXED);
		try {
			const run = phpRun(dir);
			expect([...mixed.files.keys()].sort()).toEqual([...run.files.keys()].sort());
			for (const [path, body] of run.files) {
				expect(mixed.files.get(path), path).toBe(body);
			}
			expect(mixed.report).toEqual(run.report);
		} finally {
			rmSync(dir, { recursive: true, force: true });
		}
	});
});

describe.skipIf(!havePhp)('a Drupal 11 extension left as written still types its children', () => {
	const files = new Map([
		['base/base.info.yml', "name: Base\ntype: module\ncore_version_requirement: '>=11'\n"],
		[
			'base/src/Base.php',
			'<?php\n\nnamespace Drupal\\base;\n\nclass Base {\n\tpublic function run($a) {\n\t\treturn $a;\n\t}\n}\n'
		],
		['kid/kid.info.yml', 'name: Kid\ntype: module\ncore_version_requirement: ^10 || ^11\n'],
		[
			'kid/src/Kid.php',
			'<?php\n\nnamespace Drupal\\kid;\n\nuse Drupal\\base\\Base;\n\nclass Kid extends Base {\n\tpublic function run(array $a) {\n\t\treturn $a;\n\t}\n}\n'
		]
	]);

	it('drops the child type the parent leaves untyped, as the PHP run does', () => {
		const ts = rewriteTree(files);
		expect(ts.files.get('base/src/Base.php')).toBe(files.get('base/src/Base.php'));
		expect(ts.files.get('kid/src/Kid.php')).toContain('public function run($a)');

		const dir = writeTree(files);
		try {
			const php = phpRun(dir);
			for (const [path, body] of php.files) {
				expect(ts.files.get(path), path).toBe(body);
			}
			expect(ts.report).toEqual(php.report);
		} finally {
			rmSync(dir, { recursive: true, force: true });
		}
	});
});

describe.skipIf(!havePhp)('a later extension calling a name a Drupal 7 module renames', () => {
	it('keeps the later call to the core name, as the PHP run does', () => {
		const files = new Map([
			['views/views.info', 'name = Views\ncore = 7.x\n'],
			[
				'views/views.module',
				'<?php\n\nfunction views_theme($a) {\n\treturn views_theme_helper($a);\n}\n\nfunction views_theme_helper($a) {\n\treturn $a;\n}\n'
			],
			[
				'd11mod/d11mod.info.yml',
				'name: D11 Mod\ntype: module\ncore_version_requirement: ^11\n'
			],
			[
				'd11mod/d11mod.module',
				'<?php\n\nfunction d11mod_run($a) {\n\treturn views_theme($a);\n}\n'
			]
		]);
		const ts = rewriteTree(files, { renameCoreCollisions: new Map([['views', []]]) });
		expect(ts.files.get('d11mod/d11mod.module')).toContain('return views_theme($a);');
		expect(ts.files.get('anachron_views/anachron_views.module')).toContain(
			'function anachron_views_theme($a)'
		);

		const dir = writeTree(files);
		try {
			const php = phpPipeline(dir, { views: [] }) as unknown as ReturnType<typeof phpRun>;
			for (const [path, body] of php.files) {
				expect(ts.files.get(path), path).toBe(body);
			}
			expect(ts.report).toEqual(php.report);
		} finally {
			rmSync(dir, { recursive: true, force: true });
		}
	});
});

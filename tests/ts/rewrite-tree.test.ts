import { spawnSync } from 'node:child_process';
import { join, resolve } from 'node:path';
import { describe, expect, it } from 'bun:test';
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

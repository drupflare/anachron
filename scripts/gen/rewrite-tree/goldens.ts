/**
 * Records what the two CLIs write for the tree in `tests/fixtures/rewrite-tree/source`.
 *
 *   bun scripts/gen/rewrite-tree/goldens.ts          rewrite expected/ and expected.json
 *   bun scripts/gen/rewrite-tree/goldens.ts --check  fail if they disagree with the PHP CLIs
 *
 * `bin/convert-info.php` runs first, then `bin/rewrite-syntax.php` over its output, as `rewriteTree()`
 * does. Each file the second run writes goes to `expected/`, and the two reports go to `expected.json`
 * in the shape `rewriteTree()` returns.
 */

import { spawnSync } from 'node:child_process';
import {
	existsSync,
	mkdtempSync,
	readFileSync,
	readdirSync,
	rmSync,
	statSync,
	writeFileSync,
	mkdirSync
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join, relative, resolve } from 'node:path';
import type { TreeReport } from '../../../ts/rewrite-tree';

const ROOT = resolve(import.meta.dirname, '..', '..', '..');
const FIXTURES = join(ROOT, 'tests', 'fixtures', 'rewrite-tree');

/** the CLI reports, cut to the fields `rewriteTree()` returns */
export type TreeGolden = TreeReport;

function walk(dir: string, out: string[]): void {
	for (const name of readdirSync(dir)) {
		const p = join(dir, name);
		if (statSync(p).isDirectory()) walk(p, out);
		else out.push(p);
	}
}

/** the files under a directory, keyed by relative path, read as latin1 bytes */
export function readTree(dir: string): Map<string, string> {
	const paths: string[] = [];
	walk(dir, paths);
	return new Map(paths.map((p) => [relative(dir, p), readFileSync(p, 'latin1')]));
}

/** runs convert-info.php and then rewrite-syntax.php over the source, and returns what they wrote */
export function phpRun(source: string): { files: Map<string, string>; report: TreeGolden } {
	const work = mkdtempSync(join(tmpdir(), 'cfw-tree-goldens-'));
	try {
		const info = join(work, 'info');
		const syntax = join(work, 'syntax');
		const convert = spawnSync(
			'php',
			['-d', 'display_errors=0', join(ROOT, 'bin', 'convert-info.php'), source, info],
			{
				encoding: 'utf8'
			}
		);
		if (convert.status !== 0) throw new Error(`convert-info.php exited ${convert.status}`);
		const rewrite = spawnSync(
			'php',
			['-d', 'display_errors=0', join(ROOT, 'bin', 'rewrite-syntax.php'), info, syntax],
			{
				encoding: 'utf8'
			}
		);
		if (rewrite.status !== 0) throw new Error(`rewrite-syntax.php exited ${rewrite.status}`);
		const infoReport = JSON.parse(convert.stdout) as TreeGolden['info'];
		const syntaxReport = JSON.parse(rewrite.stdout) as TreeGolden['syntax'];
		return {
			files: readTree(syntax),
			report: {
				info: infoReport,
				syntax: {
					files: syntaxReport.files,
					php: syntaxReport.php,
					changed: syntaxReport.changed,
					refused: syntaxReport.refused
				}
			}
		};
	} finally {
		rmSync(work, { recursive: true, force: true });
	}
}

if (import.meta.main) {
	const source = join(FIXTURES, 'source');
	const run = phpRun(source);
	const expectedDir = join(FIXTURES, 'expected');
	const text = `${JSON.stringify(run.report, null, '\t')}\n`;
	const target = join(FIXTURES, 'expected.json');
	if (process.argv.includes('--check')) {
		const recorded = existsSync(target) ? readFileSync(target, 'utf8') : '';
		const recordedFiles = existsSync(expectedDir) ? readTree(expectedDir) : new Map();
		const same =
			recorded === text &&
			recordedFiles.size === run.files.size &&
			[...run.files].every(([p, body]) => recordedFiles.get(p) === body);
		if (!same) {
			console.error('the recorded rewrite-tree answers disagree with the PHP CLIs');
			process.exit(1);
		}
		console.log('the recorded rewrite-tree answers match the PHP CLIs');
	} else {
		rmSync(expectedDir, { recursive: true, force: true });
		for (const [path, body] of run.files) {
			const out = join(expectedDir, path);
			mkdirSync(join(out, '..'), { recursive: true });
			writeFileSync(out, Buffer.from(body, 'latin1'));
		}
		writeFileSync(target, text);
		console.log(`wrote ${expectedDir} (${run.files.size} files) and ${target}`);
	}
}

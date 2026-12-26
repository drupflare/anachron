/**
 * Records what the PHP ingest does with the collision move, for the TypeScript port in
 * `ts/collision-ingest.ts` and `ts/rewrite-tree.ts`.
 *
 *   bun scripts/gen/collision-ingest/goldens.ts          rewrite the expected answers
 *   bun scripts/gen/collision-ingest/goldens.ts --check  fail if they disagree with PHP
 *
 * Two parts, both written to `tests/fixtures/collision-ingest/`:
 *
 * - `expected.json` runs `CollisionIngest::declared`, `apply`, `aliasModuleLiterals`, `rowLoads`,
 *   `themeHooks` and `searchTypes` on each case in `cases.json`, and records the names, the renamed and refused rows,
 *   and the files after.
 *   It also records `ModuleAliases::TABLE`, `ModuleAliases::DISPATCHERS` and
 *   `CollisionIngest::FORWARDED`, so the TypeScript tables cannot drift from PHP without a failing check.
 * - `tree/expected/` and `tree/expected.json` run `bin/convert-info.php` with the rename flag and a
 *   collision file per module in `tree/collisions.json`, then `bin/rewrite-syntax.php` over its
 *   output. The TypeScript `rewriteTree()` with the same rows has to write the same bytes and report
 *   the same fields.
 */

import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { readTree } from '../rewrite-tree/goldens';

const ROOT = resolve(import.meta.dirname, '..', '..', '..');
const FIXTURES = join(ROOT, 'tests', 'fixtures', 'collision-ingest');
const TREE = join(FIXTURES, 'tree');

/** one case of `cases.json` */
export type CollisionCase = {
	name: string;
	files: Record<string, string>;
	legacy: string[];
	names: string[];
	skip?: string[];
};

/** one row of a collision file: the `scripts/core-collisions.ts` columns */
export type CollisionRow = { kind: string; name: string; location: string };

/** what the PHP ingest answered for one case */
export type CaseGolden = {
	name: string;
	declared: string[];
	renamed: unknown[];
	refused: unknown[];
	files: Record<string, string>;
};

/** the PHP tables and the per-case answers */
export type CollisionGoldens = {
	aliases: Record<string, string>;
	dispatchers: string[];
	forwarded: string[];
	cases: CaseGolden[];
};

/** the reports and files of one pipeline run, in the shape `rewriteTree()` returns */
export type TreeGolden = {
	info: Record<string, unknown>;
	syntax: Record<string, unknown>;
};

function runPhp(args: string[], input = ''): string {
	const run = spawnSync('php', ['-d', 'display_errors=0', ...args], {
		input,
		encoding: 'utf8'
	});
	if (run.status !== 0)
		throw new Error(`php ${args[0]} exited ${run.status}: ${run.stderr.slice(0, 300)}`);
	return run.stdout;
}

const CASE_SCRIPT = `<?php
require ${JSON.stringify(join(ROOT, 'src', 'Php', 'CollisionRenamer.php'))};
require ${JSON.stringify(join(ROOT, 'src', 'Drupal', 'Extension', 'ModuleAliases.php'))};
require ${JSON.stringify(join(ROOT, 'src', 'Drupal', 'Extension', 'CollisionIngest.php'))};
use Drupflare\\Anachron\\Drupal\\Extension\\CollisionIngest;
use Drupflare\\Anachron\\Drupal\\Extension\\ModuleAliases;
$base = $argv[1];
$cases = json_decode(stream_get_contents(STDIN), true);
$out = [];
foreach ($cases as $index => $case) {
	$dir = "$base/case$index";
	mkdir($dir, 0777, true);
	foreach ($case['files'] as $path => $code) {
		$full = "$dir/$path";
		if (!is_dir(dirname($full))) {
			mkdir(dirname($full), 0777, true);
		}
		file_put_contents($full, $code);
	}
	$declared = CollisionIngest::declared($dir, $case['legacy']);
	$report = CollisionIngest::apply($dir, $case['names'], $case['skip'] ?? []);
	CollisionIngest::aliasModuleLiterals($dir);
	CollisionIngest::rowLoads($dir);
	CollisionIngest::themeHooks($dir);
	CollisionIngest::searchTypes($dir);
	$files = [];
	$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
	foreach ($walk as $file) {
		if ($file->isFile()) {
			$files[substr($file->getPathname(), strlen($dir) + 1)] = file_get_contents($file->getPathname());
		}
	}
	ksort($files);
	$out[] = [
		'name' => $case['name'],
		'declared' => $declared,
		'renamed' => $report['renamed'],
		'refused' => $report['refused'],
		'files' => (object) $files,
	];
}
echo json_encode(
	[
		'aliases' => ModuleAliases::TABLE,
		'dispatchers' => ModuleAliases::DISPATCHERS,
		'forwarded' => CollisionIngest::FORWARDED,
		'cases' => $out,
	],
	JSON_THROW_ON_ERROR,
);`;

/** runs the PHP ingest over each case in a scratch directory */
export function phpCases(cases: readonly CollisionCase[]): CollisionGoldens {
	const work = mkdtempSync(join(tmpdir(), 'cfw-ci-cases-'));
	try {
		const script = join(work, 'run.php');
		writeFileSync(script, CASE_SCRIPT);
		return JSON.parse(
			runPhp([script, join(work, 'tree')], JSON.stringify(cases))
		) as CollisionGoldens;
	} finally {
		rmSync(work, { recursive: true, force: true });
	}
}

/** the rows a collision file holds, in the TSV form `scripts/core-collisions.ts` prints */
function tsv(rows: readonly CollisionRow[]): string {
	return (
		[
			['kind', 'name', 'location'].join('\t'),
			...rows.map((r) => [r.kind, r.name, r.location].join('\t'))
		].join('\n') + '\n'
	);
}

/** runs convert-info.php with the rename flag, then rewrite-syntax.php, over a source tree */
export function phpPipeline(
	source: string,
	collisions: Record<string, CollisionRow[]>
): { files: Map<string, string>; report: TreeGolden } {
	const work = mkdtempSync(join(tmpdir(), 'cfw-ci-tree-'));
	try {
		const flags: string[] = [];
		for (const [legacy, rows] of Object.entries(collisions)) {
			const file = join(work, `${legacy}.tsv`);
			writeFileSync(file, tsv(rows));
			flags.push(`--collisions=${legacy}=${file}`);
		}
		const info = join(work, 'info');
		const syntax = join(work, 'syntax');
		const convert = runPhp([
			join(ROOT, 'bin', 'convert-info.php'),
			source,
			info,
			'--rename-core-collisions',
			...flags
		]);
		const rewrite = runPhp([join(ROOT, 'bin', 'rewrite-syntax.php'), info, syntax]);
		return {
			files: readTree(syntax),
			report: {
				info: JSON.parse(convert) as Record<string, unknown>,
				syntax: JSON.parse(rewrite) as Record<string, unknown>
			}
		};
	} finally {
		rmSync(work, { recursive: true, force: true });
	}
}

if (import.meta.main) {
	const cases = JSON.parse(readFileSync(join(FIXTURES, 'cases.json'), 'utf8')) as CollisionCase[];
	const collisions = JSON.parse(readFileSync(join(TREE, 'collisions.json'), 'utf8')) as Record<
		string,
		CollisionRow[]
	>;
	const cased = `${JSON.stringify(phpCases(cases), null, '\t')}\n`;
	const pipeline = phpPipeline(join(TREE, 'source'), collisions);
	const piped = `${JSON.stringify(pipeline.report, null, '\t')}\n`;
	const targets = [
		[join(FIXTURES, 'expected.json'), cased],
		[join(TREE, 'expected.json'), piped]
	] as const;
	const expectedDir = join(TREE, 'expected');
	if (process.argv.includes('--check')) {
		const stale = targets.filter(
			([path, text]) => !existsSync(path) || readFileSync(path, 'utf8') !== text
		);
		const filesDiffer = (() => {
			if (!existsSync(expectedDir)) return true;
			const recorded = readTree(expectedDir);
			return (
				recorded.size !== pipeline.files.size ||
				[...pipeline.files].some(([p, body]) => recorded.get(p) !== body)
			);
		})();
		if (stale.length > 0 || filesDiffer) {
			console.error('the recorded collision-ingest answers disagree with the PHP ingest');
			process.exit(1);
		}
		console.log('the recorded collision-ingest answers match the PHP ingest');
	} else {
		for (const [path, text] of targets) {
			mkdirSync(dirname(path), { recursive: true });
			writeFileSync(path, text);
		}
		rmSync(expectedDir, { recursive: true, force: true });
		for (const [path, body] of pipeline.files) {
			const out = join(expectedDir, path);
			mkdirSync(dirname(out), { recursive: true });
			writeFileSync(out, Buffer.from(body, 'latin1'));
		}
		console.log(
			`wrote ${targets.map(([p]) => p).join(' and ')} and ${expectedDir} (${pipeline.files.size} files)`
		);
	}
}

/**
 * Records what anachron's PHP `ParameterTypeRewriter` does to each tree in
 * `tests/fixtures/parameter-type/cases.json`.
 *
 *   bun scripts/gen/parameter-type/goldens.ts          rewrite expected.json
 *   bun scripts/gen/parameter-type/goldens.ts --check  fail if expected.json disagrees with PHP
 *
 * Each case is a tree of files. Every file is indexed first, merged the way the CLI merges them
 * (the first file to declare a name keeps it), and then rewritten against that index. The spec
 * holds the TypeScript rewrite to these answers, so they come from the PHP class and are never
 * edited by hand.
 */

import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const ROOT = resolve(import.meta.dirname, '..', '..', '..');
const FIXTURES = join(ROOT, 'tests', 'fixtures', 'parameter-type');
const CLASS_PATH = join('src', 'Php', 'ParameterTypeRewriter.php');

/** a tree of sources keyed by path, in the order the CLI reads them */
export type ParameterTypeTree = Record<string, string>;

/** one named tree the rewrite is run on */
export type GoldenCase = { name: string; files: ParameterTypeTree };

/** what the PHP class answers for a tree: each file rewritten */
export type Golden = { name: string; files: ParameterTypeTree };

/** this repository's root, or undefined when the PHP class is not in the tree */
export function parameterTypeCheckout(): string | undefined {
	return existsSync(join(ROOT, CLASS_PATH)) ? ROOT : undefined;
}

function runPhp(script: string, input: string): string {
	const work = mkdtempSync(join(tmpdir(), 'cfw-param-goldens-'));
	try {
		const file = join(work, 'run.php');
		writeFileSync(file, script);
		const run = spawnSync('php', [file], {
			input,
			encoding: 'utf8',
			maxBuffer: 64 * 1024 * 1024
		});
		if (run.status !== 0)
			throw new Error(`php exited ${run.status}: ${run.stderr.slice(0, 300)}`);
		return run.stdout;
	} finally {
		rmSync(work, { recursive: true, force: true });
	}
}

/** runs the PHP class over every tree */
export function phpGoldens(dir: string, cases: readonly GoldenCase[]): Golden[] {
	const script = `<?php
require ${JSON.stringify(join(dir, CLASS_PATH))};
$cases = json_decode(stream_get_contents(STDIN), true);
$out = [];
foreach ($cases as $case) {
	$rewriter = new Drupflare\\Anachron\\Php\\ParameterTypeRewriter();
	$tree = [];
	foreach ($case['files'] as $code) {
		$tree += $rewriter->index($code);
	}
	$files = [];
	foreach ($case['files'] as $path => $code) {
		$files[$path] = $rewriter->rewrite($code, $tree);
	}
	$out[] = ['name' => $case['name'], 'files' => $files];
}
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);`;
	return JSON.parse(runPhp(script, JSON.stringify(cases))) as Golden[];
}

/** the cases the spec runs */
export function readCases(): GoldenCase[] {
	return JSON.parse(readFileSync(join(FIXTURES, 'cases.json'), 'utf8')) as GoldenCase[];
}

if (import.meta.main) {
	const dir = parameterTypeCheckout();
	if (dir === undefined) {
		console.error(`${CLASS_PATH} is missing`);
		process.exit(2);
	}
	const text = `${JSON.stringify(phpGoldens(dir, readCases()), null, '\t')}\n`;
	const target = join(FIXTURES, 'expected.json');
	if (process.argv.includes('--check')) {
		if (!existsSync(target) || readFileSync(target, 'utf8') !== text) {
			console.error('expected.json disagrees with the PHP ParameterTypeRewriter');
			process.exit(1);
		}
		console.log('expected.json matches the PHP ParameterTypeRewriter');
	} else {
		writeFileSync(target, text);
		console.log(`wrote ${target}`);
	}
}

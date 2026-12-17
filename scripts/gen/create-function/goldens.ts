/**
 * Records what anachron's PHP `SyntaxRewriter` does to each case in
 * `tests/fixtures/create-function/cases.json`.
 *
 *   bun scripts/gen/create-function/goldens.ts          rewrite expected.json
 *   bun scripts/gen/create-function/goldens.ts --check  fail if expected.json disagrees with PHP
 *
 * Every case holds only create_function calls, so the PHP rewrite with no options answers for that
 * form alone. The spec holds `ts/create-function.ts` to these answers, so they come from the PHP
 * class and are never edited by hand.
 */

import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const ROOT = resolve(import.meta.dirname, '..', '..', '..');
const FIXTURES = join(ROOT, 'tests', 'fixtures', 'create-function');

/** one source the rewrite is run on */
export type GoldenCase = { name: string; code: string };

/** what the PHP class answered for a case */
export type Golden = {
	name: string;
	code: string;
	refused: { line: number; reason: string }[];
};

/** this repository's root, or undefined when the PHP class is not in the tree */
export function createFunctionCheckout(): string | undefined {
	return existsSync(join(ROOT, 'src', 'Php', 'SyntaxRewriter.php')) ? ROOT : undefined;
}

function runPhp(script: string, input: string): string {
	const work = mkdtempSync(join(tmpdir(), 'cfw-cf-goldens-'));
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

/** runs the PHP class over the cases */
export function phpGoldens(dir: string, cases: readonly GoldenCase[]): Golden[] {
	const script = `<?php
require ${JSON.stringify(join(dir, 'src', 'Php', 'SyntaxRewriter.php'))};
$cases = json_decode(stream_get_contents(STDIN), true);
$out = [];
foreach ($cases as $case) {
	$refused = [];
	$code = (new Drupflare\\Anachron\\Php\\SyntaxRewriter())->rewrite($case['code'], $refused);
	$out[] = ['name' => $case['name'], 'code' => $code, 'refused' => $refused];
}
echo json_encode($out, JSON_THROW_ON_ERROR);`;
	return JSON.parse(runPhp(script, JSON.stringify(cases))) as Golden[];
}

/** the cases the spec runs */
export function readCases(): GoldenCase[] {
	return JSON.parse(readFileSync(join(FIXTURES, 'cases.json'), 'utf8')) as GoldenCase[];
}

if (import.meta.main) {
	const dir = createFunctionCheckout();
	if (dir === undefined) {
		console.error('src/Php/SyntaxRewriter.php is missing');
		process.exit(2);
	}
	const text = `${JSON.stringify(phpGoldens(dir, readCases()), null, '\t')}\n`;
	const target = join(FIXTURES, 'expected.json');
	if (process.argv.includes('--check')) {
		if (!existsSync(target) || readFileSync(target, 'utf8') !== text) {
			console.error('expected.json disagrees with the PHP SyntaxRewriter');
			process.exit(1);
		}
		console.log('expected.json matches the PHP SyntaxRewriter');
	} else {
		writeFileSync(target, text);
		console.log(`wrote ${target}`);
	}
}

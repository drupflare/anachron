/**
 * Records what anachron's PHP `DeprecationRewriter` does to each case in
 * `tests/fixtures/deprecations/cases.json`.
 *
 *   bun scripts/gen/deprecations/goldens.ts          rewrite expected.json
 *   bun scripts/gen/deprecations/goldens.ts --check  fail if expected.json disagrees with PHP
 *
 * The spec holds the TypeScript rewrite to these answers, so they come from the PHP class and are
 * never edited by hand.
 */

import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import type { DeprecationRefused } from '../../../ts/deprecations';

const ROOT = resolve(import.meta.dirname, '..', '..', '..');
const FIXTURES = join(ROOT, 'tests', 'fixtures', 'deprecations');

/** one source the rewrite is run on; `allowDynamicProperties` is true when left out */
export type GoldenCase = {
	name: string;
	code: string;
	allowDynamicProperties?: boolean;
};

/** what the PHP class answered for a case */
export type Golden = {
	name: string;
	code: string;
	refused: DeprecationRefused[];
};

/** this repository's root, or undefined when the PHP class is not in the tree */
export function deprecationsCheckout(): string | undefined {
	return existsSync(join(ROOT, 'src', 'Php', 'DeprecationRewriter.php')) ? ROOT : undefined;
}

function runPhp(script: string, input: string): string {
	const work = mkdtempSync(join(tmpdir(), 'cfw-dep-goldens-'));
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
require ${JSON.stringify(join(dir, 'src', 'Php', 'DeprecationRewriter.php'))};
$cases = json_decode(stream_get_contents(STDIN), true);
$out = [];
foreach ($cases as $case) {
	$rewriter = new Drupflare\\Anachron\\Php\\DeprecationRewriter($case['allowDynamicProperties'] ?? true);
	$refused = [];
	$code = $rewriter->rewrite($case['code'], $refused);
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
	const dir = deprecationsCheckout();
	if (dir === undefined) {
		console.error('src/Php/DeprecationRewriter.php is missing');
		process.exit(2);
	}
	const text = `${JSON.stringify(phpGoldens(dir, readCases()), null, '\t')}\n`;
	const target = join(FIXTURES, 'expected.json');
	if (process.argv.includes('--check')) {
		if (!existsSync(target) || readFileSync(target, 'utf8') !== text) {
			console.error('expected.json disagrees with the PHP DeprecationRewriter');
			process.exit(1);
		}
		console.log('expected.json matches the PHP DeprecationRewriter');
	} else {
		writeFileSync(target, text);
		console.log(`wrote ${target}`);
	}
}

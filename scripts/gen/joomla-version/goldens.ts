/**
 * Records what anachron's PHP `JoomlaVersion` and `Joomla3Manifest` answer for each case in
 * `tests/fixtures/joomla-version/cases.json`.
 *
 *   bun scripts/gen/joomla-version/goldens.ts          rewrite expected.json
 *   bun scripts/gen/joomla-version/goldens.ts --check  fail if expected.json disagrees with PHP
 *
 * A case has a `kind`: `code` runs `JoomlaVersion::rewrite()`, `manifest` runs `isJoomla3()`,
 * `root` runs `isManifest()`, `marker` runs `namesJoomla4()`, and `governs` runs `governs()`. The spec holds the TypeScript port to
 * these answers, so they come from the PHP classes and are never edited by hand.
 */

import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const ROOT = resolve(import.meta.dirname, '..', '..', '..');
const FIXTURES = join(ROOT, 'tests', 'fixtures', 'joomla-version');

/** one case, by kind; a `code` case rewrites a source, the others answer a boolean */
export type GoldenCase =
	| { name: string; kind: 'code'; code: string; joomla3: boolean; installer?: boolean }
	| { name: string; kind: 'manifest' | 'root'; xml: string }
	| { name: string; kind: 'marker'; code: string }
	| { name: string; kind: 'governs'; manifests: Record<string, boolean>; relative: string };

/** what the PHP classes answered for a case */
export type Golden = { name: string; value: string | boolean };

/** this repository's root, or undefined when the PHP classes are not in the tree */
export function versionCheckout(): string | undefined {
	return existsSync(join(ROOT, 'src', 'Joomla', 'Rewrite', 'JoomlaVersion.php'))
		? ROOT
		: undefined;
}

function runPhp(script: string, input: string): string {
	const work = mkdtempSync(join(tmpdir(), 'cfw-joomla-version-goldens-'));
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

/** runs the PHP classes over the cases */
export function phpGoldens(dir: string, cases: readonly GoldenCase[]): Golden[] {
	const rewrite = join(dir, 'src', 'Joomla', 'Rewrite');
	const script = `<?php
require ${JSON.stringify(join(rewrite, 'JoomlaVersion.php'))};
require ${JSON.stringify(join(rewrite, 'Joomla3Manifest.php'))};
use Drupflare\\Anachron\\Joomla\\Rewrite\\JoomlaVersion;
use Drupflare\\Anachron\\Joomla\\Rewrite\\Joomla3Manifest;
$cases = json_decode(stream_get_contents(STDIN), true);
$out = [];
foreach ($cases as $case) {
	$value = match ($case['kind']) {
		'code' => (new JoomlaVersion())->rewrite($case['code'], $case['joomla3'], $case['installer'] ?? false),
		'manifest' => Joomla3Manifest::isJoomla3($case['xml']),
		'root' => Joomla3Manifest::isManifest($case['xml']),
		'marker' => Joomla3Manifest::namesJoomla4($case['code']),
		'governs' => Joomla3Manifest::governs($case['manifests'], $case['relative']),
	};
	$out[] = ['name' => $case['name'], 'value' => $value];
}
echo json_encode($out, JSON_THROW_ON_ERROR);`;
	return JSON.parse(runPhp(script, JSON.stringify(cases))) as Golden[];
}

/** the cases the spec runs */
export function readCases(): GoldenCase[] {
	return JSON.parse(readFileSync(join(FIXTURES, 'cases.json'), 'utf8')) as GoldenCase[];
}

if (import.meta.main) {
	const dir = versionCheckout();
	if (dir === undefined) {
		console.error('src/Joomla/Rewrite/JoomlaVersion.php is missing');
		process.exit(2);
	}
	const text = `${JSON.stringify(phpGoldens(dir, readCases()), null, '\t')}\n`;
	const target = join(FIXTURES, 'expected.json');
	if (process.argv.includes('--check')) {
		if (!existsSync(target) || readFileSync(target, 'utf8') !== text) {
			console.error('expected.json disagrees with the PHP JoomlaVersion and Joomla3Manifest');
			process.exit(1);
		}
		console.log('expected.json matches the PHP JoomlaVersion and Joomla3Manifest');
	} else {
		writeFileSync(target, text);
		console.log(`wrote ${target}`);
	}
}

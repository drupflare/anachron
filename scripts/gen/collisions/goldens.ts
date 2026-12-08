/**
 * Records what anachron's PHP `CollisionRenamer` does to each case in
 * `tests/fixtures/collisions/cases.json`.
 *
 *   bun scripts/gen/collisions/goldens.ts          rewrite expected.json
 *   bun scripts/gen/collisions/goldens.ts --check  fail if expected.json disagrees with PHP
 *
 * The spec holds the TypeScript rename to these answers, so they come from the PHP class and are
 * never edited by hand. A case that sets no `dispatchers` runs with `ModuleAliases::DISPATCHERS`, the
 * list the ingest passes, and `phpDispatchers` reads that list for the spec.
 */

import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import type { CollisionRefused, CollisionRenamed } from '../../../ts/collisions';

const ROOT = resolve(import.meta.dirname, '..', '..', '..');
const FIXTURES = join(ROOT, 'tests', 'fixtures', 'collisions');

/** one input the rename is run on; a path in `files` must not be a whole number */
export type GoldenCase = {
	name: string;
	files: Record<string, string>;
	names: string[];
	prefix?: string;
	dispatchers?: string[];
};

/** what the PHP class answered for a case */
export type Golden = {
	name: string;
	files: Record<string, string>;
	renamed: CollisionRenamed[];
	refused: CollisionRefused[];
};

/** this repository's root, or undefined when the PHP class is not in the tree */
export function collisionsCheckout(): string | undefined {
	return existsSync(join(ROOT, 'src', 'Php', 'CollisionRenamer.php')) ? ROOT : undefined;
}

function runPhp(script: string, input: string): string {
	const work = mkdtempSync(join(tmpdir(), 'cfw-col-goldens-'));
	try {
		const file = join(work, 'run.php');
		writeFileSync(file, script);
		const run = spawnSync('php', [file], { input, encoding: 'utf8' });
		if (run.status !== 0)
			throw new Error(`php exited ${run.status}: ${run.stderr.slice(0, 300)}`);
		return run.stdout;
	} finally {
		rmSync(work, { recursive: true, force: true });
	}
}

/** the hook dispatcher list the ingest passes to the PHP class */
export function phpDispatchers(dir: string): string[] {
	const script = `<?php
require ${JSON.stringify(join(dir, 'src', 'Drupal', 'Extension', 'ModuleAliases.php'))};
echo json_encode(Drupflare\\Anachron\\Drupal\\Extension\\ModuleAliases::DISPATCHERS);`;
	return JSON.parse(runPhp(script, '')) as string[];
}

/** runs the PHP class over the cases */
export function phpGoldens(dir: string, cases: readonly GoldenCase[]): Golden[] {
	const script = `<?php
require ${JSON.stringify(join(dir, 'src', 'Php', 'CollisionRenamer.php'))};
require ${JSON.stringify(join(dir, 'src', 'Drupal', 'Extension', 'ModuleAliases.php'))};
$cases = json_decode(stream_get_contents(STDIN), true);
$out = [];
foreach ($cases as $case) {
	$renamer = new Drupflare\\Anachron\\Php\\CollisionRenamer(
		$case['prefix'] ?? 'anachron_',
		$case['dispatchers'] ?? Drupflare\\Anachron\\Drupal\\Extension\\ModuleAliases::DISPATCHERS,
	);
	$renamed = [];
	$refused = [];
	$files = $renamer->rename($case['files'], $case['names'], $renamed, $refused);
	$out[] = [
		'name' => $case['name'],
		'files' => (object) $files,
		'renamed' => $renamed,
		'refused' => $refused,
	];
}
echo json_encode($out, JSON_THROW_ON_ERROR);`;
	return JSON.parse(runPhp(script, JSON.stringify(cases))) as Golden[];
}

/** the cases the spec runs */
export function readCases(): GoldenCase[] {
	return JSON.parse(readFileSync(join(FIXTURES, 'cases.json'), 'utf8')) as GoldenCase[];
}

if (import.meta.main) {
	const dir = collisionsCheckout();
	if (dir === undefined) {
		console.error('src/Php/CollisionRenamer.php is missing');
		process.exit(2);
	}
	const text = `${JSON.stringify(phpGoldens(dir, readCases()), null, '\t')}\n`;
	const target = join(FIXTURES, 'expected.json');
	if (process.argv.includes('--check')) {
		if (!existsSync(target) || readFileSync(target, 'utf8') !== text) {
			console.error('expected.json disagrees with the PHP CollisionRenamer');
			process.exit(1);
		}
		console.log('expected.json matches the PHP CollisionRenamer');
	} else {
		writeFileSync(target, text);
		console.log(`wrote ${target}`);
	}
}

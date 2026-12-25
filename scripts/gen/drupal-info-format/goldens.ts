/**
 * Records what Drupal 7's `drupal_parse_info_format()` (src/Drupal/functions/common.php) answers for
 * each text in `tests/fixtures/drupal-info-format/cases.json`.
 *
 *   bun scripts/gen/drupal-info-format/goldens.ts          rewrite expected.json
 *   bun scripts/gen/drupal-info-format/goldens.ts --check  fail if expected.json disagrees with PHP
 *
 * Each answer is the parsed array as `json_encode()` writes it and as the converter writes it to
 * YAML. Both keep the order of the keys, so the TypeScript parser has to keep it too.
 */

import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const ROOT = resolve(import.meta.dirname, '..', '..', '..');
const FIXTURES = join(ROOT, 'tests', 'fixtures', 'drupal-info-format');
const PARSER_PATH = join('src', 'Drupal', 'functions', 'common.php');
const CONVERTER_PATH = join('src', 'Drupal', 'Extension', 'LegacyInfoConverter.php');

/** one `.info` text the parser reads */
export type InfoTextCase = { name: string; text: string };

/** what PHP answers: the parsed array as JSON and as YAML */
export type InfoTextGolden = { name: string; json: string; yaml: string };

/** this repository's root, or undefined when the PHP functions are not in the tree */
export function infoFormatCheckout(): string | undefined {
	return existsSync(join(ROOT, PARSER_PATH)) && existsSync(join(ROOT, CONVERTER_PATH))
		? ROOT
		: undefined;
}

function runPhp(script: string, input: string): string {
	const work = mkdtempSync(join(tmpdir(), 'cfw-infofmt-goldens-'));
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

/** runs drupal_parse_info_format() over the texts */
export function phpGoldens(dir: string, cases: readonly InfoTextCase[]): InfoTextGolden[] {
	const script = `<?php
require ${JSON.stringify(join(dir, PARSER_PATH))};
require ${JSON.stringify(join(dir, CONVERTER_PATH))};
$cases = json_decode(stream_get_contents(STDIN), true);
$out = [];
foreach ($cases as $case) {
	$parsed = drupal_parse_info_format($case['text']);
	$out[] = [
		'name' => $case['name'],
		'json' => json_encode($parsed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
		'yaml' => Drupflare\\Anachron\\Drupal\\Extension\\LegacyInfoConverter::toYaml($parsed),
	];
}
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);`;
	return JSON.parse(runPhp(script, JSON.stringify(cases))) as InfoTextGolden[];
}

/** the cases the spec runs */
export function readCases(): InfoTextCase[] {
	return JSON.parse(readFileSync(join(FIXTURES, 'cases.json'), 'utf8')) as InfoTextCase[];
}

if (import.meta.main) {
	const dir = infoFormatCheckout();
	if (dir === undefined) {
		console.error(`${PARSER_PATH} or ${CONVERTER_PATH} is missing`);
		process.exit(2);
	}
	const text = `${JSON.stringify(phpGoldens(dir, readCases()), null, '\t')}\n`;
	const target = join(FIXTURES, 'expected.json');
	if (process.argv.includes('--check')) {
		if (!existsSync(target) || readFileSync(target, 'utf8') !== text) {
			console.error('expected.json disagrees with drupal_parse_info_format()');
			process.exit(1);
		}
		console.log('expected.json matches drupal_parse_info_format()');
	} else {
		writeFileSync(target, text);
		console.log(`wrote ${target}`);
	}
}

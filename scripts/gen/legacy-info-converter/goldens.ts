/**
 * Records what anachron's PHP `LegacyInfoConverter` answers for each case in
 * `tests/fixtures/legacy-info-converter/cases.json`.
 *
 *   bun scripts/gen/legacy-info-converter/goldens.ts          rewrite expected.json
 *   bun scripts/gen/legacy-info-converter/goldens.ts --check  fail if expected.json disagrees with PHP
 *
 * A case gives the parsed info as JSON. Lists are JSON arrays and maps are JSON objects with no
 * integer-like key, since JavaScript does not keep the order of those. `fromJson` and `phpJson`
 * here are the same mapping on the TypeScript side, so the answers compare as strings.
 */

import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { type PhpArray, type PhpValue, phpKey } from '../../../ts/drupal-info-format';

const ROOT = resolve(import.meta.dirname, '..', '..', '..');
const FIXTURES = join(ROOT, 'tests', 'fixtures', 'legacy-info-converter');
const CLASS_PATH = join('src', 'Drupal', 'Extension', 'LegacyInfoConverter.php');

/** one conversion: the parsed info, its extensions, and the arguments of `convert()` */
export type InfoCase = {
	name: string;
	info: unknown;
	extensions: string[];
	type: string;
	aliases: Record<string, string>;
	machineName: string;
};

/** what the PHP class answers: the kind, the YAML, the dropped list and the converted array as JSON */
export type InfoGolden = {
	name: string;
	kind: string;
	yaml: string;
	dropped: string[];
	info: string;
};

/** a JSON value as the parsed info array it stands for; a JSON object keeps its key order */
export function fromJson(value: unknown): PhpValue {
	if (value === null || typeof value === 'string' || typeof value === 'boolean') return value;
	if (typeof value === 'number') return value;
	if (Array.isArray(value)) return new Map(value.map((item, at) => [at, fromJson(item)]));
	const out: PhpArray = new Map();
	for (const [key, item] of Object.entries(value as Record<string, unknown>)) {
		out.set(phpKey(key), fromJson(item));
	}
	return out;
}

/** the JSON that PHP's json_encode() writes for the same array: a list when its keys are 0..n-1 */
export function phpJson(value: PhpValue): string {
	if (value === null || typeof value !== 'object') return JSON.stringify(value);
	const keys = [...value.keys()];
	if (keys.every((key, at) => key === at)) {
		return `[${[...value.values()].map(phpJson).join(',')}]`;
	}
	const entries = [...value].map(
		([key, item]) => `${JSON.stringify(String(key))}:${phpJson(item)}`
	);
	return `{${entries.join(',')}}`;
}

/** this repository's root, or undefined when the PHP class is not in the tree */
export function infoConverterCheckout(): string | undefined {
	return existsSync(join(ROOT, CLASS_PATH)) ? ROOT : undefined;
}

function runPhp(script: string, input: string): string {
	const work = mkdtempSync(join(tmpdir(), 'cfw-info-goldens-'));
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
export function phpGoldens(dir: string, cases: readonly InfoCase[]): InfoGolden[] {
	const script = `<?php
require ${JSON.stringify(join(dir, CLASS_PATH))};
$cases = json_decode(stream_get_contents(STDIN), true);
$out = [];
foreach ($cases as $case) {
	$result = Drupflare\\Anachron\\Drupal\\Extension\\LegacyInfoConverter::convert(
		$case['info'],
		$case['type'],
		$case['aliases'],
		$case['machineName'],
	);
	$out[] = [
		'name' => $case['name'],
		'kind' => Drupflare\\Anachron\\Drupal\\Extension\\LegacyInfoConverter::kind($case['info'], $case['extensions']),
		'yaml' => Drupflare\\Anachron\\Drupal\\Extension\\LegacyInfoConverter::toYaml($result['info']),
		'dropped' => $result['dropped'],
		'info' => json_encode($result['info'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
	];
}
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);`;
	return JSON.parse(runPhp(script, JSON.stringify(cases))) as InfoGolden[];
}

/** the cases the spec runs */
export function readCases(): InfoCase[] {
	return JSON.parse(readFileSync(join(FIXTURES, 'cases.json'), 'utf8')) as InfoCase[];
}

if (import.meta.main) {
	const dir = infoConverterCheckout();
	if (dir === undefined) {
		console.error(`${CLASS_PATH} is missing`);
		process.exit(2);
	}
	const text = `${JSON.stringify(phpGoldens(dir, readCases()), null, '\t')}\n`;
	const target = join(FIXTURES, 'expected.json');
	if (process.argv.includes('--check')) {
		if (!existsSync(target) || readFileSync(target, 'utf8') !== text) {
			console.error('expected.json disagrees with the PHP LegacyInfoConverter');
			process.exit(1);
		}
		console.log('expected.json matches the PHP LegacyInfoConverter');
	} else {
		writeFileSync(target, text);
		console.log(`wrote ${target}`);
	}
}

import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	type Golden,
	type GoldenCase,
	phpGoldens,
	yamlDuplicatesCheckout
} from '../../scripts/gen/yaml-duplicates/goldens';
import { dedupeYamlKeys } from '../../ts/yaml-duplicates';
import cases from '../fixtures/yaml-duplicates/cases.json';
import expected from '../fixtures/yaml-duplicates/expected.json';

/**
 * The delivery-time duplicate-key rewrite, held to anachron's PHP `LegacyYamlRewriter`.
 *
 * `expected.json` is what the PHP class answers for each case in `cases.json`, recorded by
 * `scripts/gen/yaml-duplicates/goldens.ts`; the TypeScript rewrite has to match it byte for byte,
 * row for row. The check against PHP skips when the checkout or `php` is absent, so the goldens
 * carry the comparison on a machine without either.
 */

const CHECKOUT = yamlDuplicatesCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

describe('the TypeScript rewrite against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const input = inputs[at] as GoldenCase;
		const golden = goldens[at] as Golden;
		const done = dedupeYamlKeys(input.code);
		expect(done.code).toBe(golden.code);
		expect(done.refused).toEqual(golden.refused);
	});

	it('records one answer for every case', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});

	it('rewrites twice to the same text as once', () => {
		for (const input of inputs) {
			const once = dedupeYamlKeys(input.code).code;
			expect(dedupeYamlKeys(once).code, input.name).toBe(once);
		}
	});

	it('keeps the last value of a repeated key', () => {
		expect(dedupeYamlKeys('a: 1\nb: x\na: 2\na: 3\n').code).toBe('b: x\na: 3\n');
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP class answers now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	serviceDriftCheckout,
	phpGoldens,
	type Golden,
	type GoldenCase
} from '../../scripts/gen/service-drift/goldens';
import { rewriteServicePhp, rewriteServiceYaml } from '../../ts/service-drift';
import cases from '../fixtures/service-drift/cases.json';
import expected from '../fixtures/service-drift/expected.json';

/**
 * The delivery-time service rewrite, held to anachron's PHP `LegacyServiceRewriter`.
 *
 * `expected.json` is what the PHP class answers for each case in `cases.json`, recorded by
 * `scripts/gen/service-drift/goldens.ts`; the TypeScript rewrite has to match it byte for byte, row
 * for row. The check against PHP skips when the checkout or `php` is absent, so the goldens carry
 * the comparison on a machine without either.
 */

const CHECKOUT = serviceDriftCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

function rewrite(input: GoldenCase) {
	return input.kind === 'php' ? rewriteServicePhp(input.code) : rewriteServiceYaml(input.code);
}

describe('the TypeScript rewrite against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const input = inputs[at] as GoldenCase;
		const golden = goldens[at] as Golden;
		const done = rewrite(input);
		expect(done.code).toBe(golden.code);
		expect(done.refused).toEqual(golden.refused);
	});

	it('records one answer for every case', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});

	it('keeps the line count of every answer', () => {
		const lines = (text: string): number => text.split('\n').length;
		for (const input of inputs) {
			expect(lines(rewrite(input).code), input.name).toBe(lines(input.code));
		}
	});

	it('rewrites twice to the same text as once', () => {
		for (const input of inputs) {
			const once = rewrite(input).code;
			const twice = rewrite({ ...input, code: once }).code;
			expect(twice, input.name).toBe(once);
		}
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP class answers now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

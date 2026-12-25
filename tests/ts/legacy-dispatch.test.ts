import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	legacyDispatchCheckout,
	phpGoldens,
	type Golden,
	type GoldenCase
} from '../../scripts/gen/legacy-dispatch/goldens';
import { rewriteDispatch } from '../../ts/legacy-dispatch';
import cases from '../fixtures/legacy-dispatch/cases.json';
import expected from '../fixtures/legacy-dispatch/expected.json';

/**
 * The delivery-time dispatch argument swap, held to anachron's PHP `LegacyDispatchRewriter`.
 *
 * `expected.json` is what the PHP class answers for each case in `cases.json`, recorded by
 * `scripts/gen/legacy-dispatch/goldens.ts`; the TypeScript rewrite has to match it byte for byte.
 * The check against PHP skips when the checkout or `php` is absent, so the goldens carry the
 * comparison on a machine without either.
 */

const CHECKOUT = legacyDispatchCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

describe('the TypeScript rewrite against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const input = inputs[at] as GoldenCase;
		const golden = goldens[at] as Golden;
		expect(rewriteDispatch(input.code)).toBe(golden.code);
	});

	it('records one answer for every case', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});

	it('keeps the line count of every answer', () => {
		const lines = (text: string): number => text.split('\n').length;
		for (const input of inputs) {
			expect(lines(rewriteDispatch(input.code)), input.name).toBe(lines(input.code));
		}
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP class answers now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

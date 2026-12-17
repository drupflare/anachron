import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	createFunctionCheckout,
	phpGoldens,
	type Golden,
	type GoldenCase
} from '../../scripts/gen/create-function/goldens';
import { rewriteCreateFunction } from '../../ts/create-function';
import cases from '../fixtures/create-function/cases.json';
import expected from '../fixtures/create-function/expected.json';

/**
 * The delivery-time create_function rewrite, held to anachron's PHP `SyntaxRewriter`.
 *
 * `expected.json` is what the PHP class answers for each case in `cases.json`, recorded by
 * `scripts/gen/create-function/goldens.ts`; the TypeScript rewrite has to match it byte for byte,
 * call for call. The check against PHP skips when the checkout or `php` is absent, so the goldens
 * carry the comparison on a machine without either.
 */

const CHECKOUT = createFunctionCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

describe('the TypeScript rewrite against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const input = inputs[at] as GoldenCase;
		const golden = goldens[at] as Golden;
		const done = rewriteCreateFunction(input.code);
		expect(done.code).toBe(golden.code);
		expect(done.refused).toEqual(golden.refused);
	});

	it('records one answer for every case', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});

	it('keeps the line count of every answer', () => {
		const lines = (text: string): number => (text.match(/\n/g) ?? []).length;
		for (const input of inputs) {
			expect(lines(rewriteCreateFunction(input.code).code), input.name).toBe(
				lines(input.code)
			);
		}
	});

	it('rewrites twice to the same text as once', () => {
		for (const input of inputs) {
			const once = rewriteCreateFunction(input.code).code;
			expect(rewriteCreateFunction(once).code, input.name).toBe(once);
		}
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP class answers now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

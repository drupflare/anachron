import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	legacyImportCheckout,
	phpGoldens,
	type Golden,
	type GoldenCase
} from '../../scripts/gen/legacy-import/goldens';
import { rewriteImports } from '../../ts/legacy-import';
import cases from '../fixtures/legacy-import/cases.json';
import expected from '../fixtures/legacy-import/expected.json';

/**
 * The delivery-time import rewrite, held to anachron's PHP `LegacyImportRewriter`.
 *
 * `expected.json` is what the PHP class answers for each case in `cases.json`, recorded by
 * `scripts/gen/legacy-import/goldens.ts`; the TypeScript rewrite has to match it byte for byte,
 * refusal lists included. The check against PHP skips when the checkout or `php` is absent, so the
 * goldens carry the comparison on a machine without either.
 */

const CHECKOUT = legacyImportCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

describe('the TypeScript rewrite against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const input = inputs[at] as GoldenCase;
		const golden = goldens[at] as Golden;
		const done = rewriteImports(input.code);
		expect(done.code).toBe(golden.code);
		expect(done.refused).toEqual(golden.refused);
	});

	it('records one answer for every case', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});

	it('keeps the line count of every answer', () => {
		const lines = (text: string): number => text.split('\n').length;
		for (const input of inputs) {
			expect(lines(rewriteImports(input.code).code), input.name).toBe(lines(input.code));
		}
	});

	it('rewrites twice to the same text as once', () => {
		for (const input of inputs) {
			const once = rewriteImports(input.code).code;
			expect(rewriteImports(once).code, input.name).toBe(once);
		}
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP class answers now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

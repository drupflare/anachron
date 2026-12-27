import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	callRewriterCheckout,
	phpGoldens,
	type Golden,
	type GoldenCase
} from '../../scripts/gen/joomla-calls/goldens';
import { rewriteCalls } from '../../ts/joomla-calls';
import cases from '../fixtures/joomla-calls/cases.json';
import expected from '../fixtures/joomla-calls/expected.json';

/**
 * The Joomla 6 call rewrite, held to anachron's PHP `CallRewriter`.
 *
 * `expected.json` is what the PHP class answers for each case in `cases.json`, recorded by
 * `scripts/gen/joomla-calls/goldens.ts`; the TypeScript rewrite has to match it byte for byte. The
 * check against PHP skips when the checkout or `php` is absent, so the goldens carry the comparison
 * on a machine without either.
 */

const CHECKOUT = callRewriterCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

describe('the TypeScript call rewrite against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const input = inputs[at] as GoldenCase;
		const golden = goldens[at] as Golden;
		expect(rewriteCalls(input.code)).toBe(golden.code);
	});

	it('records one answer for every case', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});

	it('keeps the line count of every answer', () => {
		const lines = (text: string): number => (text.match(/\n/g) ?? []).length;
		for (const input of inputs) {
			expect(lines(rewriteCalls(input.code)), input.name).toBe(lines(input.code));
		}
	});

	it('leaves a source alone when no call matches', () => {
		const source = '<?php $a = $b + 1;\n';
		expect(rewriteCalls(source)).toBe(source);
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP class answers now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

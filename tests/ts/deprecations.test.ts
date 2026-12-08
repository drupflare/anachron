import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	deprecationsCheckout,
	phpGoldens,
	type Golden,
	type GoldenCase
} from '../../scripts/gen/deprecations/goldens';
import { rewriteDeprecations } from '../../ts/deprecations';
import { tokenize } from '../../ts/php-tokens';
import cases from '../fixtures/deprecations/cases.json';
import expected from '../fixtures/deprecations/expected.json';

/**
 * The delivery-time deprecation rewrite, held to anachron's PHP `DeprecationRewriter`.
 *
 * `expected.json` is what the PHP class answers for each case in `cases.json`, recorded by
 * `scripts/gen/deprecations/goldens.ts`; the TypeScript rewrite has to match it byte for byte, row
 * for row. The check against PHP skips when the checkout or `php` is absent, so the goldens carry
 * the comparison on a machine without either.
 */

const CHECKOUT = deprecationsCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

describe('the TypeScript rewrite against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const input = inputs[at] as GoldenCase;
		const golden = goldens[at] as Golden;
		const done = rewriteDeprecations(input.code, {
			allowDynamicProperties: input.allowDynamicProperties
		});
		expect(done.code).toBe(golden.code);
		expect(done.refused).toEqual(golden.refused);
	});

	it('records one answer for every case', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});

	it('tokenizes every case without losing a byte', () => {
		for (const input of inputs) {
			expect(
				tokenize(input.code)
					.map((t) => t.s)
					.join(''),
				input.name
			).toBe(input.code);
		}
	});

	it('keeps the line count of every answer', () => {
		const lines = (text: string): number => (text.match(/\r\n|\r|\n/g) ?? []).length;
		for (const input of inputs) {
			expect(lines(rewriteDeprecations(input.code).code), input.name).toBe(lines(input.code));
		}
	});

	it('rewrites twice to the same text as once', () => {
		for (const input of inputs) {
			const options = { allowDynamicProperties: input.allowDynamicProperties };
			const once = rewriteDeprecations(input.code, options).code;
			expect(rewriteDeprecations(once, options).code, input.name).toBe(once);
		}
	});

	it('turns the dynamic property attribute on when no option is given', () => {
		expect(rewriteDeprecations('<?php class A {}').code).toBe(
			'<?php #[\\AllowDynamicProperties] class A {}'
		);
		expect(
			rewriteDeprecations('<?php class A {}', { allowDynamicProperties: false }).code
		).toBe('<?php class A {}');
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP class answers now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

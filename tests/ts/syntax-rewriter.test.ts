import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	phpGoldens,
	syntaxRewriterCheckout,
	type Golden,
	type GoldenCase
} from '../../scripts/gen/syntax-rewriter/goldens';
import { rewriteSyntax } from '../../ts/syntax-rewriter';
import cases from '../fixtures/syntax-rewriter/cases.json';
import expected from '../fixtures/syntax-rewriter/expected.json';

/**
 * The delivery-time syntax rewrite, held to anachron's PHP `SyntaxRewriter`.
 *
 * `expected.json` is what the PHP class answers for each case in `cases.json`, recorded by
 * `scripts/gen/syntax-rewriter/goldens.ts`; the TypeScript rewrite has to match it byte for byte,
 * refusal lists included. The check against PHP skips when the checkout or `php` is absent, so the
 * goldens carry the comparison on a machine without either.
 */

const CHECKOUT = syntaxRewriterCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

function optionsOf(input: GoldenCase) {
	return {
		requestTime: input.requestTime,
		untypedParameters: input.untypedParameters,
		legacyCalls: input.legacyCalls,
		numericComparisons: input.numericComparisons,
		deprecations: input.deprecations
	};
}

describe('the TypeScript rewrite against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const input = inputs[at] as GoldenCase;
		const golden = goldens[at] as Golden;
		const done = rewriteSyntax(input.code, optionsOf(input));
		expect(done.code).toBe(golden.code);
		expect(done.refused).toEqual(golden.refused);
	});

	it('records one answer for every case', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});

	it('keeps the line count of every answer', () => {
		const lines = (text: string): number => (text.match(/\n/g) ?? []).length;
		for (const input of inputs) {
			expect(lines(rewriteSyntax(input.code, optionsOf(input)).code), input.name).toBe(
				lines(input.code)
			);
		}
	});

	it('leaves a source alone when nothing applies', () => {
		const source = '<?php $a = $b + 1;\n';
		expect(rewriteSyntax(source).code).toBe(source);
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP class answers now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

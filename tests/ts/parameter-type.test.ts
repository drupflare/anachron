import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	parameterTypeCheckout,
	phpGoldens,
	type Golden,
	type GoldenCase,
	type ParameterTypeTree
} from '../../scripts/gen/parameter-type/goldens';
import { parameterTypeIndex, rewriteParameterTypes } from '../../ts/parameter-type';
import cases from '../fixtures/parameter-type/cases.json';
import expected from '../fixtures/parameter-type/expected.json';

/**
 * The parameter type rewrite over a tree, held to anachron's PHP `ParameterTypeRewriter`.
 *
 * `expected.json` is what the PHP class answers for each tree in `cases.json`, recorded by
 * `scripts/gen/parameter-type/goldens.ts`. The TypeScript rewrite has to match it file for file,
 * byte for byte. The check against PHP skips when the checkout or `php` is absent, so the goldens
 * carry the comparison on a machine without either.
 */

const CHECKOUT = parameterTypeCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

/** rewrites every file of a tree against the index of the whole tree, as the CLI does */
function rewriteTree(tree: ParameterTypeTree): ParameterTypeTree {
	const index = parameterTypeIndex(Object.values(tree));
	return Object.fromEntries(
		Object.entries(tree).map(([path, code]) => [path, rewriteParameterTypes(code, index)])
	);
}

describe('the TypeScript rewrite against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const input = inputs[at] as GoldenCase;
		const golden = goldens[at] as Golden;
		expect(rewriteTree(input.files)).toEqual(golden.files);
	});

	it('records one answer for every case, with every file', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
		for (const [at, input] of inputs.entries()) {
			expect(Object.keys((goldens[at] as Golden).files)).toEqual(Object.keys(input.files));
		}
	});

	it('keeps the line count of every file', () => {
		const lines = (text: string): number => text.split('\n').length;
		for (const input of inputs) {
			const done = rewriteTree(input.files);
			for (const [path, code] of Object.entries(input.files)) {
				expect(lines(done[path] as string), `${input.name}: ${path}`).toBe(lines(code));
			}
		}
	});

	it('rewrites twice to the same text as once', () => {
		for (const input of inputs) {
			const once = rewriteTree(input.files);
			expect(rewriteTree(once), input.name).toEqual(once);
		}
	});

	it('returns the source unchanged when the index holds no untyped parent', () => {
		const code = '<?php\nclass Child extends Base {\n\tpublic function f(int $a) {}\n}\n';
		expect(rewriteParameterTypes(code, parameterTypeIndex([]))).toBe(code);
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP class answers now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

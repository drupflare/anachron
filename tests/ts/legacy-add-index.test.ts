import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	legacyAddIndexCheckout,
	phpGoldens,
	type Golden,
	type GoldenCase
} from '../../scripts/gen/legacy-add-index/goldens';
import { rewriteAddIndex } from '../../ts/legacy-add-index';
import cases from '../fixtures/legacy-add-index/cases.json';
import expected from '../fixtures/legacy-add-index/expected.json';

/**
 * The three-argument `->addIndex()` to `db_index_spec()` rewrite, held to anachron's PHP
 * `LegacyAddIndexRewriter`.
 *
 * `expected.json` is what the PHP class answers for each case in `cases.json`, recorded by
 * `scripts/gen/legacy-add-index/goldens.ts`; the TypeScript rewrite has to match it byte for byte.
 * The check against PHP skips when the checkout or `php` is absent, so the goldens carry the
 * comparison on a machine without either.
 */

const CHECKOUT = legacyAddIndexCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

describe('the TypeScript rewrite against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const input = inputs[at] as GoldenCase;
		const golden = goldens[at] as Golden;
		expect(rewriteAddIndex(input.code)).toBe(golden.code);
	});

	it('records one answer for every case', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP class answers now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

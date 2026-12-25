import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	hookInfoCheckout,
	phpGoldens,
	type Golden,
	type GoldenCase
} from '../../scripts/gen/legacy-hook-info/goldens';
import { rewriteHookInfo } from '../../ts/legacy-hook-info';
import cases from '../fixtures/legacy-hook-info/cases.json';
import expected from '../fixtures/legacy-hook-info/expected.json';

/**
 * The delivery-time `hook_hook_info` wrapper, held to anachron's PHP `HookInfoRewriter`.
 *
 * `expected.json` is what the PHP class answers for each case in `cases.json`, recorded by
 * `scripts/gen/legacy-hook-info/goldens.ts`; the TypeScript rewrite has to match it byte for byte.
 * The check against PHP skips when the checkout or `php` is absent, so the goldens carry the
 * comparison on a machine without either.
 */

const CHECKOUT = hookInfoCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

describe('the TypeScript rewrite against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const input = inputs[at] as GoldenCase;
		const golden = goldens[at] as Golden;
		expect(rewriteHookInfo(input.code)).toBe(golden.code);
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

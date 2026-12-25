import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	legacyConfigExportCheckout,
	phpGoldens,
	type Golden,
	type GoldenCase
} from '../../scripts/gen/legacy-config-export/goldens';
import { rewriteConfigExport } from '../../ts/legacy-config-export';
import cases from '../fixtures/legacy-config-export/cases.json';
import expected from '../fixtures/legacy-config-export/expected.json';

/**
 * The delivery-time config export rewrite, held to anachron's PHP `LegacyConfigExportRewriter`.
 *
 * `expected.json` is what the PHP class answers for each case in `cases.json`, recorded by
 * `scripts/gen/legacy-config-export/goldens.ts`; the TypeScript rewrite has to match it byte for
 * byte. The port takes byte strings, so the UTF-8 text of a case is passed as its bytes, one char
 * per byte. The check against PHP skips when the checkout or `php` is absent.
 */

const CHECKOUT = legacyConfigExportCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

/** the UTF-8 bytes of a text, one char per byte, as PHP reads them */
const bytes = (text: string): string => Buffer.from(text, 'utf8').toString('latin1');

function rewrite(input: GoldenCase): string {
	return rewriteConfigExport(bytes(input.code), bytes(input.schema));
}

describe('the TypeScript rewrite against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const input = inputs[at] as GoldenCase;
		const golden = goldens[at] as Golden;
		expect(rewrite(input)).toBe(bytes(golden.code));
	});

	it('records one answer for every case', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});

	it('adds no line to any answer', () => {
		const lines = (text: string): number => text.split('\n').length;
		for (const input of inputs) {
			expect(lines(rewrite(input)), input.name).toBe(lines(bytes(input.code)));
		}
	});

	it('rewrites twice to the same text as once', () => {
		for (const input of inputs) {
			const once = rewriteConfigExport(bytes(input.code), bytes(input.schema));
			expect(rewriteConfigExport(once, bytes(input.schema)), input.name).toBe(once);
		}
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP class answers now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

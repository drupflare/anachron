import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	collisionsCheckout,
	phpDispatchers,
	phpGoldens,
	type Golden,
	type GoldenCase
} from '../../scripts/gen/collisions/goldens';
import { HOOK_DISPATCHERS, renameCollisions } from '../../ts/collisions';
import { tokenize } from '../../ts/php-tokens';
import cases from '../fixtures/collisions/cases.json';
import expected from '../fixtures/collisions/expected.json';

/**
 * The delivery-time collision rename, held to anachron's PHP `CollisionRenamer`.
 *
 * `expected.json` is what the PHP class answers for each case in `cases.json`, recorded by
 * `scripts/gen/collisions/goldens.ts`; the TypeScript rename has to match it byte for byte, row for
 * row. The check against PHP skips when the checkout or `php` is absent, so the goldens carry the
 * comparison on a machine without either.
 */

const CHECKOUT = collisionsCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

describe('the TypeScript rename against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const input = inputs[at] as GoldenCase;
		const golden = goldens[at] as Golden;
		const done = renameCollisions(input.files, input.names, {
			prefix: input.prefix,
			dispatchers: input.dispatchers
		});
		expect(Object.entries(done.files)).toEqual(Object.entries(golden.files));
		expect(done.renamed).toEqual(golden.renamed);
		expect(done.refused).toEqual(golden.refused);
	});

	it('records one answer for every case', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});

	it('tokenizes every case without losing a byte', () => {
		for (const input of inputs) {
			for (const [path, source] of Object.entries(input.files)) {
				expect(
					tokenize(source)
						.map((t) => t.s)
						.join(''),
					`${input.name}: ${path}`
				).toBe(source);
			}
		}
	});

	it('answers the paths it was given', () => {
		const out = renameCollisions({ a: '<?php views_theme();', b: '<?php 1;' }, ['views_theme']);
		expect(Object.keys(out.files)).toEqual(['a', 'b']);
		expect(out.files.a).toBe('<?php anachron_views_theme();');
		expect(out.files.b).toBe('<?php 1;');
	});

	it('takes anachron_ and the hook dispatchers when no options are given', () => {
		const src = "<?php\nmodule_invoke_all('views_theme');\nviews_theme();\n";
		const bare = renameCollisions({ m: src }, ['views_theme']);
		const given = renameCollisions({ m: src }, ['views_theme'], {
			prefix: 'anachron_',
			dispatchers: HOOK_DISPATCHERS
		});
		expect(bare).toEqual(given);
		expect(bare.files.m).toContain("module_invoke_all('views_theme')");
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP class answers now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});

	it('use the dispatcher list the ingest passes', () => {
		expect(phpDispatchers(CHECKOUT as string)).toEqual([...HOOK_DISPATCHERS]);
	});
});

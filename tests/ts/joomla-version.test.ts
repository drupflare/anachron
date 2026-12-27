import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	phpGoldens,
	versionCheckout,
	type Golden,
	type GoldenCase
} from '../../scripts/gen/joomla-version/goldens';
import { rewriteJoomlaVersion } from '../../ts/joomla-version';
import { governs, isJoomla3, isManifest, namesJoomla4 } from '../../ts/joomla3-manifest';
import cases from '../fixtures/joomla-version/cases.json';
import expected from '../fixtures/joomla-version/expected.json';

/**
 * The installer maximum, the Joomla 3 `JVERSION` read and the manifest decision, held to the PHP
 * `JoomlaVersion` and `Joomla3Manifest`.
 *
 * `expected.json` is what the PHP classes answer for each case in `cases.json`, recorded by
 * `scripts/gen/joomla-version/goldens.ts`. The check against PHP skips when the checkout or `php`
 * is absent.
 */

const CHECKOUT = versionCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as Golden[];
const inputs = cases as unknown as GoldenCase[];

/** the TypeScript answer for one case, by its kind */
function answer(input: GoldenCase): string | boolean {
	switch (input.kind) {
		case 'code':
			return rewriteJoomlaVersion(input.code, input.joomla3, input.installer);
		case 'manifest':
			return isJoomla3(input.xml);
		case 'root':
			return isManifest(input.xml);
		case 'marker':
			return namesJoomla4(input.code);
		case 'governs':
			return governs(input.manifests, input.relative);
	}
}

describe('the TypeScript version rewrite against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		const golden = goldens[at] as Golden;
		expect(answer(inputs[at] as GoldenCase)).toEqual(golden.value);
	});

	it('records one answer for every case', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP classes answer now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

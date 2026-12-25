import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	infoFormatCheckout,
	phpGoldens,
	type InfoTextCase,
	type InfoTextGolden
} from '../../scripts/gen/drupal-info-format/goldens';
import { parseInfoFormat, stripslashes } from '../../ts/drupal-info-format';
import { phpJson } from '../../scripts/gen/legacy-info-converter/goldens';
import { toYaml } from '../../ts/legacy-info-converter';
import cases from '../fixtures/drupal-info-format/cases.json';
import expected from '../fixtures/drupal-info-format/expected.json';

/**
 * The `.info` parser, held to Drupal 7's `drupal_parse_info_format()` in anachron's
 * `src/Drupal/functions/common.php`.
 *
 * `expected.json` is what PHP answers for each text in `cases.json`, recorded by
 * `scripts/gen/drupal-info-format/goldens.ts`. The parsed array, as JSON and as YAML, has to match
 * byte for byte. The check against PHP skips when the checkout or `php` is absent.
 */

const CHECKOUT = infoFormatCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as InfoTextGolden[];
const inputs = cases as unknown as InfoTextCase[];

function answer(input: InfoTextCase): InfoTextGolden {
	const parsed = parseInfoFormat(input.text);
	return { name: input.name, json: phpJson(parsed), yaml: toYaml(parsed) };
}

describe('the TypeScript parser against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		expect(answer(inputs[at] as InfoTextCase)).toEqual(goldens[at] as InfoTextGolden);
	});

	it('records one answer for every text', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});

	it('stripslashes drops a trailing backslash and reads \\0 as NUL', () => {
		expect(stripslashes('a\\')).toBe('a');
		expect(stripslashes('a\\0b')).toBe('a\0b');
		expect(stripslashes('a\\\\b')).toBe('a\\b');
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP functions answer now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

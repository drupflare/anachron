import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'bun:test';
import {
	fromJson,
	infoConverterCheckout,
	phpGoldens,
	phpJson,
	type InfoCase,
	type InfoGolden
} from '../../scripts/gen/legacy-info-converter/goldens';
import { type PhpArray } from '../../ts/drupal-info-format';
import { convertInfo, kindOf, toYaml } from '../../ts/legacy-info-converter';
import cases from '../fixtures/legacy-info-converter/cases.json';
import expected from '../fixtures/legacy-info-converter/expected.json';

/**
 * The `.info` to `.info.yml` conversion, held to anachron's PHP `LegacyInfoConverter`.
 *
 * `expected.json` is what the PHP class answers for each case in `cases.json`, recorded by
 * `scripts/gen/legacy-info-converter/goldens.ts`. The kind, the YAML, the dropped list and the
 * converted array have to match byte for byte. The check against PHP skips when the checkout or
 * `php` is absent, so the goldens carry the comparison on a machine without either.
 */

const CHECKOUT = infoConverterCheckout();
const havePhp = spawnSync('php', ['-v']).status === 0;
const goldens = expected as unknown as InfoGolden[];
const inputs = cases as unknown as InfoCase[];

function answer(input: InfoCase): InfoGolden {
	const info = fromJson(input.info) as PhpArray;
	const converted = convertInfo(
		info,
		input.type,
		new Map(Object.entries(input.aliases)),
		input.machineName
	);
	return {
		name: input.name,
		kind: kindOf(info, input.extensions),
		yaml: toYaml(converted.info),
		dropped: converted.dropped,
		info: phpJson(converted.info)
	};
}

describe('the TypeScript conversion against the recorded PHP answers', () => {
	it.each(inputs.map((c, at) => [c.name, at] as const))('%s', (_name, at) => {
		expect(answer(inputs[at] as InfoCase)).toEqual(goldens[at] as InfoGolden);
	});

	it('records one answer for every case', () => {
		expect(goldens.map((g) => g.name)).toEqual(inputs.map((c) => c.name));
	});

	it('throws for a files entry that is not a string, as PHP does under strict types', () => {
		const info = fromJson({ name: 'X', files: [['nested']] }) as PhpArray;
		expect(() => convertInfo(info, 'module', new Map([['x', 'y']]), 'x')).toThrow(TypeError);
	});
});

describe.skipIf(CHECKOUT === undefined || !havePhp)('the recorded answers against anachron', () => {
	it('are what the PHP class answers now', () => {
		expect(phpGoldens(CHECKOUT as string, inputs)).toEqual(goldens);
	});
});

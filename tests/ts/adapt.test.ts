import { describe, expect, it } from 'bun:test';
import { adaptTree } from '../../ts/adapt';

const lock = (version: string): string =>
	JSON.stringify({ packages: [{ name: 'drupal/core', version }] });

const COUNTABLE =
	'<?php\nclass Rows implements \\Countable {\n\tpublic function count() {\n\t\treturn 3;\n\t}\n}\n';

describe('adaptTree', () => {
	const tree = new Map([
		['views/views.info', 'name = Views\ncore = 7.x\n'],
		['views/views.module', '<?php\nfunction views_help() {}\n'],
		['ten/ten.info.yml', "name: Ten\ntype: module\ncore_version_requirement: '^10'\n"],
		['ten/src/Rows.php', COUNTABLE],
		['logo.png', '\x89PNG\x00\xff']
	]);

	it('converts, renames, types and names the switches in one call', () => {
		const before = new Map(tree);
		const out = adaptTree(tree, { composerLock: lock('11.4.15') });

		expect(out.core).toBe('11.4.15');
		expect(out.files.get('anachron_views/anachron_views.module')).toContain(
			'function anachron_views_help'
		);
		expect(out.files.get('ten/src/Rows.php')).toContain('count(): int');
		expect(out.report.returnTypes.byPath).toEqual({ 'ten/src/Rows.php': 1 });
		expect(out.files.get('logo.png')).toBe('\x89PNG\x00\xff');
		expect(out.switches).toEqual([
			'anachron_ignore_core_requirement',
			'anachron_legacy_field_access'
		]);
		expect(tree).toEqual(before);
	});

	it('leaves a Drupal 11 only extension byte for byte, return types included', () => {
		const eleven = new Map([
			[
				'eleven/eleven.info.yml',
				"name: Eleven\ntype: module\ncore_version_requirement: '>=11'\n"
			],
			['eleven/src/Rows.php', COUNTABLE],
			['ten/ten.info.yml', "name: Ten\ntype: module\ncore_version_requirement: '^10'\n"],
			['ten/src/Rows.php', COUNTABLE]
		]);
		const out = adaptTree(eleven);
		expect(out.files.get('eleven/src/Rows.php')).toBe(COUNTABLE);
		expect(out.files.get('eleven/eleven.info.yml')).toBe(eleven.get('eleven/eleven.info.yml'));
		expect(out.files.get('ten/src/Rows.php')).toContain('count(): int');
		expect(out.report.returnTypes.byPath).toEqual({ 'ten/src/Rows.php': 1 });
	});

	it('asks for no switch when every extension admits Drupal 11', () => {
		const info = 'name: M\ntype: module\ncore_version_requirement: ^10.3 || ^11\n';
		expect(adaptTree(new Map([['m/m.info.yml', info]])).switches).toEqual([]);
		expect(adaptTree(new Map([['m/m.info.yml', 'name: M\ncore: 8.x\n']])).switches).toEqual([
			'anachron_ignore_core_requirement'
		]);
	});

	it('refuses a core outside the supported range', () => {
		expect(() => adaptTree(new Map(), { composerLock: lock('10.5.1') })).toThrow('10.5.1');
		expect(() => adaptTree(new Map(), { composerLock: lock('11.2.9') })).toThrow('11.2.9');
		expect(() => adaptTree(new Map(), { composerLock: '{}' })).toThrow('no drupal/core');
	});
});

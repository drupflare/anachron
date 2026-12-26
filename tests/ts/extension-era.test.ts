import { describe, expect, it } from 'bun:test';
import { extensionEra } from '../../ts/extension-era';

/** the tree as paths, every file's contents empty unless given */
function tree(paths: string[], bodies: Record<string, string> = {}): Map<string, string> {
	return new Map(paths.map((path) => [path, bodies[path] ?? '']));
}

describe('extensionEra', () => {
	it('marks every file of a root Drupal 7 extension', () => {
		const era = extensionEra(tree(['d7.info', 'd7.module', 'd7.install']));
		expect(era.of('d7.module')).toBe(true);
		expect(era.of('d7.install')).toBe(true);
	});

	it('counts a loose file of an all-D7 tree as Drupal 7, outside any extension', () => {
		const era = extensionEra(tree(['d7/d7.info', 'd7/d7.module']));
		expect(era.of('loose.php')).toBeUndefined();
		expect(era.drupal7('loose.php')).toBe(true);
	});

	it('gives a nested Drupal 7 module inside a Drupal 10 profile its own era', () => {
		const era = extensionEra(
			tree([
				'profile/profile.info.yml',
				'profile/profile.module',
				'profile/modules/old/old.info',
				'profile/modules/old/old.module'
			])
		);
		expect(era.of('profile/modules/old/old.module')).toBe(true);
		expect(era.of('profile/profile.module')).toBe(false);
		expect(era.of('profile/themes/t/t.theme')).toBe(false);
	});

	it('reads a .info beside its generated .info.yml as Drupal 7, in either order', () => {
		expect(extensionEra(tree(['m/m.info', 'm/m.info.yml'])).of('m/m.module')).toBe(true);
		expect(extensionEra(tree(['m/m.info.yml', 'm/m.info'])).of('m/m.module')).toBe(true);
		expect(extensionEra(tree(['m/m.info.yml'])).of('m/m.module')).toBe(false);
	});

	it('gives a loose file of a mixed tree neither era, so it is not Drupal 7', () => {
		const era = extensionEra(tree(['d7/d7.info', 'd10/d10.info.yml']));
		expect(era.of('loose.php')).toBeUndefined();
		expect(era.drupal7('loose.php')).toBe(false);
	});

	it('has no era for a tree without an info file', () => {
		const era = extensionEra(tree(['x.module']));
		expect(era.of('x.module')).toBeUndefined();
		expect(era.drupal7('x.module')).toBe(false);
	});

	it('leaves as written an extension that admits Drupal 11 or later only', () => {
		for (const req of [
			'^11',
			'^11.1',
			'^11 || ^12',
			'^12',
			'>=11',
			"'>=11'",
			"'^11' # eleven"
		]) {
			const era = extensionEra(
				tree(['m/m.info.yml', 'm/m.module'], {
					'm/m.info.yml': `name: M\ncore_version_requirement: ${req}\n`
				})
			);
			expect(era.passthrough('m/m.module'), req).toBe(true);
			expect(era.of('m/m.module'), req).toBe(false);
		}
	});

	it('rewrites an extension whose requirement admits an older core, or is unreadable', () => {
		for (const req of ['^10 || ^11', '>=10', '^11 || ^10', '~11.0', '', 'x']) {
			const era = extensionEra(
				tree(['m/m.info.yml', 'm/m.module'], {
					'm/m.info.yml': `core_version_requirement: ${req}\n`
				})
			);
			expect(era.passthrough('m/m.module'), req).toBe(false);
		}
		const none = extensionEra(
			tree(['m/m.info.yml', 'm/m.module'], { 'm/m.info.yml': 'name: M\n' })
		);
		expect(none.passthrough('m/m.module')).toBe(false);
	});

	it('rewrites a Drupal 7 module even beside an eleven-only .info.yml', () => {
		const era = extensionEra(
			tree(['m/m.info', 'm/m.info.yml', 'm/m.module'], {
				'm/m.info.yml': 'core_version_requirement: ^11\n'
			})
		);
		expect(era.passthrough('m/m.module')).toBe(false);
		expect(era.of('m/m.module')).toBe(true);
	});

	it('rewrites an older nested module inside an eleven-only extension', () => {
		const era = extensionEra(
			tree(['m/m.info.yml', 'm/m.module', 'm/sub/s.info.yml', 'm/sub/s.module'], {
				'm/m.info.yml': 'core_version_requirement: ^11\n',
				'm/sub/s.info.yml': 'core_version_requirement: ^10 || ^11\n'
			})
		);
		expect(era.passthrough('m/m.module')).toBe(true);
		expect(era.passthrough('m/sub/s.module')).toBe(false);
		expect(era.of('m/sub/s.module')).toBe(false);
	});

	it('never leaves a file outside every extension as written', () => {
		const era = extensionEra(
			tree(['m/m.info.yml'], { 'm/m.info.yml': 'core_version_requirement: ^11\n' })
		);
		expect(era.passthrough('loose.php')).toBe(false);
	});
});

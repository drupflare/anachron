import { spawnSync } from 'node:child_process';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { describe, expect, it } from 'bun:test';
import { coreCollisions, moduleSymbols } from '../../ts/core-collisions';

/**
 * The core-collision lists, held to `scripts/inventory/symbols.php` and `scripts/core-collisions.ts`.
 *
 * The fixture module declares names core also declares, in the places the rules skip: a method, a
 * namespaced function and class, a file under `alpha/` that sorts before `alpha.inc`, and a copy of
 * a core name under `tests/` that is not read. The expected rows are what `scripts/core-collisions.ts`
 * prints for this module with the full core symbol list. The PHP check skips when `php` is absent.
 */

const MODULE = resolve(import.meta.dirname, '..', 'fixtures', 'core-collisions', 'module');

function readModule(dir: string): Map<string, string> {
	const out = new Map<string, string>();
	const walk = (d: string): void => {
		for (const name of readdirSync(d)) {
			const p = join(d, name);
			if (statSync(p).isDirectory()) walk(p);
			else out.set(relative(dir, p), readFileSync(p, 'latin1'));
		}
	};
	walk(dir);
	return out;
}

const files = readModule(MODULE);
const havePhp = spawnSync('php', ['-v']).status === 0;

describe('the collisions of the fixture module', () => {
	it('lists the global names core declares, at the first place they are declared', () => {
		expect(coreCollisions(files).map((c) => [c.kind, c.name, c.location].join('\t'))).toEqual([
			'class\tDrupal\tlegacy.inc:3',
			'function\tdrupal_flush_all_caches\tmod.module:3',
			'function\tuser_login_finalize\talpha/one.inc:3'
		]);
	});

	it('reads the declared names, without methods, namespaced names or skipped paths', () => {
		const symbols = moduleSymbols(files);
		expect(symbols.functions).toEqual([
			'Mod\\format_size',
			'drupal_flush_all_caches',
			'mod_helper',
			'user_login_finalize'
		]);
		expect(symbols.classes).toEqual(['Drupal', 'Mod\\Drupal', 'Thing']);
	});
});

describe.skipIf(!havePhp)('the symbols against symbols.php', () => {
	it('match the PHP inventory on the fixture module', () => {
		const run = spawnSync(
			'php',
			[
				resolve(import.meta.dirname, '..', '..', 'scripts', 'inventory', 'symbols.php'),
				MODULE
			],
			{
				encoding: 'utf8'
			}
		);
		const php = JSON.parse(run.stdout) as { functions: string[]; classes: string[] };
		const symbols = moduleSymbols(files);
		expect(symbols.functions).toEqual(php.functions);
		expect(symbols.classes).toEqual(php.classes);
	});
});

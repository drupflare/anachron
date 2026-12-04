import { expect, test } from 'bun:test';
import { mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { collisions, locate, matchNames } from './core-collisions';

function tree(files: Record<string, string>): string {
	const root = mkdtempSync(join(tmpdir(), 'coll-'));
	for (const [path, body] of Object.entries(files)) {
		const full = join(root, path);
		mkdirSync(join(full, '..'), { recursive: true });
		writeFileSync(full, body);
	}
	return root;
}

test('matchNames pairs global names case-insensitively and skips namespaced and hook_ names', () => {
	const module = {
		functions: ['views_Theme', 'views_get_view', 'hook_views_data', 'Ns\\views_x'],
		classes: ['views_handler_field_date', 'views_plugin_style']
	};
	const core = {
		functions: ['views_theme', 'hook_views_data', 'Drupal\\views\\views_get_view'],
		classes: ['views_plugin_style']
	};
	expect(matchNames(module, core)).toEqual([
		{ kind: 'class', name: 'views_plugin_style' },
		{ kind: 'function', name: 'views_Theme' }
	]);
});

test('matchNames reports nothing when the names do not meet', () => {
	expect(
		matchNames({ functions: ['a_b'], classes: [] }, { functions: ['c_d'], classes: [] })
	).toEqual([]);
});

test('locate gives the first declaration in sorted order as path:line', () => {
	const root = tree({
		'b.module': '<?php\nfunction views_theme() {}\n',
		'a/a.inc': '<?php\n\nfunction views_theme() {}\n'
	});
	expect(locate(root, [{ kind: 'function', name: 'views_theme' }])).toEqual([
		{ kind: 'function', name: 'views_theme', location: 'a/a.inc:3' }
	]);
});

test('locate reports a name it cannot find as not located', () => {
	const root = tree({ 'x.module': '<?php\n' });
	expect(locate(root, [{ kind: 'class', name: 'Missing' }])).toEqual([
		{ kind: 'class', name: 'Missing', location: 'not located' }
	]);
});

test('collisions reads the module with symbols.php and skips test directories', () => {
	const root = tree({
		'views.module': '<?php\nfunction views_theme() {}\nfunction views_get_view() {}\n',
		'tests/views.test': '<?php\nfunction views_theme() {}\n'
	});
	expect(collisions(root, { functions: ['views_theme'], classes: [] })).toEqual([
		{ kind: 'function', name: 'views_theme', location: 'views.module:2' }
	]);
});

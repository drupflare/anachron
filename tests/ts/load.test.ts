import { createHash } from 'node:crypto';
import { readdirSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { describe, expect, it } from 'bun:test';
import { readTree } from '../../scripts/gen/rewrite-tree/goldens';
import {
	buildContext,
	createLoader,
	needsRewrite,
	rewriteFile,
	rewriteFileFully,
	type FileContext
} from '../../ts/load';
import { LOAD_VERSION } from '../../ts/load-version';
import type { Collision } from '../../ts/core-collisions';
import collisionFile from '../fixtures/collision-ingest/tree/collisions.json';
import { rewriteTree } from '../../ts/rewrite-tree';

/**
 * The load-time entry point, held to the recorded CLI answers in `tests/fixtures/rewrite-tree`, to
 * itself under input reordering and a JSON round trip of its context, and to the skip check.
 */

const ROOT = resolve(import.meta.dirname, '..', '..');
const SOURCE = join(ROOT, 'tests', 'fixtures', 'rewrite-tree', 'source');
const RECORDED = readTree(join(ROOT, 'tests', 'fixtures', 'rewrite-tree', 'expected'));
const originals = readTree(SOURCE);

/** the digest of the TypeScript sources a load-time output depends on, minus the version file */
function sourceDigest(): string {
	const dir = join(ROOT, 'ts');
	const paths = [
		...readdirSync(dir).filter((name) => name.endsWith('.ts')),
		...readdirSync(join(dir, 'generated')).map((name) => join('generated', name))
	]
		.filter((path) => path !== 'load-version.ts')
		.sort();
	const hash = createHash('sha256');
	for (const path of paths) {
		hash.update(`${path}\0`);
		hash.update(readFileSync(join(dir, path)));
		hash.update('\0');
	}
	return hash.digest('hex').slice(0, 16);
}

describe('the loader against the recorded CLI answers', () => {
	const loader = createLoader(originals);

	it('lists the recorded paths, virtual ones included', () => {
		expect(loader.paths()).toEqual([...RECORDED.keys()].sort());
		expect(loader.paths()).toContain('legacy_mod/legacy_mod.info.yml');
	});

	it('reads the recorded bytes at every path', () => {
		for (const [path, body] of RECORDED) {
			expect(loader.read(path), path).toBe(body);
		}
	});

	it('reads what rewriteTree writes at every path', () => {
		const tree = rewriteTree(originals).files;
		for (const path of loader.paths()) {
			expect(loader.read(path), path).toBe(tree.get(path) as string);
		}
	});

	it('throws for a path the upload does not produce', () => {
		expect(() => loader.read('legacy_mod/missing.module')).toThrow('no file at');
		expect(() => loader.read('constructor')).toThrow('no file at');
	});

	it('writes the theme copy and its info yml as virtual paths', () => {
		const theme = new Map([
			['t/t.info', 'name = T\ncore = 7.x\nengine = phptemplate\n'],
			['t/template.php', '<?php\n']
		]);
		const virtual = createLoader(theme);
		expect(virtual.paths()).toEqual([
			't/t.info',
			't/t.info.yml',
			't/t.theme',
			't/template.php'
		]);
		expect(virtual.read('t/t.theme')).toBe(
			"<?php\n\nrequire_once __DIR__ . '/template.php';\n"
		);
	});
});

describe('the loader with the collision move', () => {
	const tree = join(ROOT, 'tests', 'fixtures', 'collision-ingest', 'tree', 'source');
	const options = {
		renameCoreCollisions: new Map(
			Object.entries(collisionFile as unknown as Record<string, Collision[]>)
		)
	};
	const sources = readTree(tree);
	const loader = createLoader(sources, options);
	const whole = rewriteTree(sources, options).files;

	it('lists what rewriteTree writes, with the moved paths', () => {
		expect(loader.paths()).toEqual([...whole.keys()].sort());
	});

	it('reads what rewriteTree writes at every path', () => {
		for (const path of loader.paths()) {
			expect(loader.read(path), path).toBe(whole.get(path) as string);
		}
	});
});

describe('the parameter type rewrite across files', () => {
	const tree = new Map([
		['m/a.php', '<?php\nclass A {\n\tfunction f($x) {}\n}\n'],
		['m/b.php', '<?php\nclass B extends A {}\n'],
		['m/c.php', '<?php\nclass C extends B {\n\tfunction f(array $x) {}\n}\n']
	]);

	it('drops a type that an ancestor two files up leaves untyped', () => {
		const code = createLoader(tree).read('m/c.php');
		expect(code).toContain('function f($x) {}');
		expect(code).not.toContain('array');
	});

	it('keeps the type when no ancestor is in the upload', () => {
		const alone = new Map([['m/c.php', tree.get('m/c.php') as string]]);
		expect(createLoader(alone).read('m/c.php')).toContain('function f(array $x) {}');
	});
});

describe('the build step', () => {
	it('gives the same context and output for the files in any order', () => {
		const reversed = new Map([...originals].reverse());
		expect(JSON.stringify(buildContext(reversed))).toBe(
			JSON.stringify(buildContext(originals))
		);
		expect(rewriteTree(reversed)).toEqual(rewriteTree(originals));
	});

	it('gives the same context and output for a fixture tree in any order, with the collision move', () => {
		const fixtures = readTree(resolve(ROOT, 'tests', 'fixtures'));
		const options = { renameCoreCollisions: new Map() };
		const reversed = new Map([...fixtures].reverse());
		expect(JSON.stringify(buildContext(reversed, options))).toBe(
			JSON.stringify(buildContext(fixtures, options))
		);
		expect(rewriteTree(reversed, options)).toEqual(rewriteTree(fixtures, options));
	});

	it('rewrites each file from its stored slice after a JSON round trip', () => {
		const context = buildContext(originals);
		for (const path of originals.keys()) {
			const slice = JSON.parse(JSON.stringify(context.files[path])) as FileContext;
			const source = originals.get(path) as string;
			for (const out of rewriteFile(path, source, slice).outputs) {
				if (context.owners[out.path] !== path) continue;
				expect(out.body, out.path).toBe(RECORDED.get(out.path) as string);
			}
		}
	});

	it('records the digest of the TypeScript sources it was built from', () => {
		expect(LOAD_VERSION).toBe(sourceDigest());
	});
});

describe('the skip check', () => {
	const fixtures = readTree(resolve(ROOT, 'tests', 'fixtures'));
	const context = buildContext(fixtures);
	const skipped = [...fixtures.keys()].filter(
		(path) => !needsRewrite(path, context.files[path] as FileContext)
	);

	it('skips some files of the fixture set', () => {
		expect(skipped.length).toBeGreaterThan(0);
	});

	it('never skips a file the full pipeline would change', () => {
		for (const path of skipped) {
			const source = fixtures.get(path) as string;
			const out = rewriteFileFully(path, source, context.files[path] as FileContext);
			expect(
				out.outputs.map((o) => [o.path, o.body]),
				path
			).toEqual([[path, source]]);
		}
	});

	it('does not skip a PHP, YAML or info file', () => {
		for (const path of fixtures.keys()) {
			if (/\.(php|module|inc|install|theme|profile|yml|yaml|info)$/.test(path)) {
				expect(needsRewrite(path, context.files[path] as FileContext), path).toBe(true);
			}
		}
	});
});

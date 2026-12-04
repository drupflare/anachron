import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';

export interface Symbols {
	functions: string[];
	classes: string[];
}

export interface Collision {
	kind: 'function' | 'class';
	name: string;
	location: string;
}

const SKIP = /(^|\/)(vendor|node_modules|\.git|tests?|Tests?|fixtures?)(\/|$)/;
const PHP = /\.(php|inc|module|install|theme|engine|profile|test)$/;
const SYMBOLS = join(import.meta.dir, 'inventory', 'symbols.php');

// Only global names can collide; a namespaced core symbol never answers to a procedural name.
function globalNames(names: string[]): Map<string, string> {
	const out = new Map<string, string>();
	for (const name of names) {
		if (!name.includes('\\')) out.set(name.toLowerCase(), name);
	}
	return out;
}

// PHP function and class names are case-insensitive, so both sides compare lowercased.
// hook_ stubs come from .api.php files, which Drupal never loads.
export function matchNames(module: Symbols, core: Symbols): Omit<Collision, 'location'>[] {
	const out: Omit<Collision, 'location'>[] = [];
	for (const [kind, mine, theirs] of [
		['function', module.functions, core.functions],
		['class', module.classes, core.classes]
	] as const) {
		const coreSet = globalNames(theirs);
		for (const name of mine) {
			if (name.includes('\\') || /^hook_/i.test(name)) continue;
			if (coreSet.has(name.toLowerCase())) out.push({ kind, name });
		}
	}
	return out.sort((a, b) => (a.kind + a.name).localeCompare(b.kind + b.name));
}

function walk(dir: string, root: string, out: string[]): void {
	for (const name of readdirSync(dir).sort()) {
		const full = join(dir, name);
		const rel = relative(root, full);
		if (SKIP.test(rel)) continue;
		if (statSync(full).isDirectory()) walk(full, root, out);
		else if (PHP.test(name)) out.push(full);
	}
}

// First declaration in sorted file order, as path:line relative to the module root.
export function locate(root: string, collisions: Omit<Collision, 'location'>[]): Collision[] {
	const files: { rel: string; lines: string[] }[] = [];
	const paths: string[] = [];
	walk(root, root, paths);
	for (const path of paths) {
		files.push({ rel: relative(root, path), lines: readFileSync(path, 'utf8').split('\n') });
	}
	const kinds = {
		function: (name: string) => new RegExp(`^\\s*function\\s+&?${name}\\s*\\(`, 'i'),
		class: (name: string) =>
			new RegExp(
				`^\\s*(?:abstract\\s+|final\\s+)?(?:class|interface|trait|enum)\\s+${name}\\b`,
				'i'
			)
	};
	return collisions.map((c) => {
		const re = kinds[c.kind](c.name);
		for (const file of files) {
			const at = file.lines.findIndex((line) => re.test(line));
			if (at !== -1) return { ...c, location: `${file.rel}:${at + 1}` };
		}
		return { ...c, location: 'not located' };
	});
}

export function collisions(moduleDir: string, core: Symbols): Collision[] {
	const root = resolve(moduleDir);
	const run = Bun.spawnSync(['php', SYMBOLS, root]);
	if (run.exitCode !== 0) throw new Error(`symbols.php failed: ${run.stderr.toString()}`);
	const module = JSON.parse(run.stdout.toString()) as Symbols;
	return locate(root, matchNames(module, core));
}

if (import.meta.main) {
	const [moduleDir, coreJson] = process.argv.slice(2);
	if (!moduleDir || !coreJson) {
		console.error('usage: bun scripts/core-collisions.ts <module-dir> <core-symbols.json>');
		process.exit(2);
	}
	const core = JSON.parse(readFileSync(coreJson, 'utf8')) as Symbols;
	console.log(['kind', 'name', 'location'].join('\t'));
	for (const c of collisions(moduleDir, core)) {
		console.log([c.kind, c.name, c.location].join('\t'));
	}
}

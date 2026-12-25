/**
 * Turns a parsed Drupal 7 `.info` array into the `.info.yml` a current core reads.
 *
 * This is the TypeScript form of the PHP `LegacyInfoConverter`. The conversion is data only: a
 * dependency on a core module Drupal 11 renamed is mapped, one on a core module it removed is
 * dropped, and a version constraint on a dependency is cut. Everything dropped comes back beside
 * the result. `tests/ts/legacy-info-converter.test.ts` holds this port to the PHP class byte for
 * byte, the YAML and the dropped list included.
 *
 * @module
 */
import { type PhpArray, type PhpKey, type PhpValue } from './drupal-info-format.js';

/** Drupal 7 core modules that Drupal 11 names differently */
export const RENAMED: ReadonlyMap<string, string> = new Map([
	['list', 'options'],
	['menu', 'menu_ui']
]);

/** Drupal 7 core modules with no Drupal 11 module of the same job */
/** Drupal 11 modules a Drupal 7 module needs that its `.info` file does not name, by machine name */
export const ADDED_DEPENDENCIES: ReadonlyMap<string, readonly string[]> = new Map([
	['views', ['history']]
]);

export const REMOVED: ReadonlySet<string> = new Set([
	'blog',
	'color',
	'dashboard',
	'field_sql_storage',
	'number',
	'openid',
	'overlay',
	'php',
	'poll',
	'profile',
	'trigger'
]);

const KEPT = [
	'name',
	'description',
	'package',
	'version',
	'project',
	'configure',
	'hidden',
	'base theme',
	'engine',
	'regions',
	'files'
];
const ENTRY = ['info', 'module', 'install', 'theme', 'profile'];
const SET_ASIDE = new Set([
	'type',
	'core',
	'core_version_requirement',
	'dependencies',
	'stylesheets',
	'scripts',
	'lifecycle',
	'libraries',
	'libraries-override',
	'libraries-extend',
	'stylesheets-remove'
]);
const PHP_TRIM = /^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g;

/** the result of a conversion: the `.info.yml` content and what the conversion removed */
export type InfoConversion = { info: PhpArray; dropped: string[] };

/** PHP `isset()` on an array key: present and not null */
function isSet(info: PhpArray, key: PhpKey): boolean {
	return info.has(key) && info.get(key) !== null;
}

/** PHP `array_is_list()` */
function isList(value: PhpArray): boolean {
	let at = 0;
	for (const key of value.keys()) {
		if (key !== at) return false;
		at++;
	}
	return true;
}

/** PHP `(string)` cast of a value; an array becomes "Array" (PHP also warns, which a caller never sees here) */
function phpString(value: PhpValue): string {
	if (value instanceof Map) return 'Array';
	if (value === true) return '1';
	if (value === false || value === null) return '';
	return String(value);
}

function list(items: string[]): PhpArray {
	return new Map(items.map((item, at) => [at, item]));
}

/** decides whether an extension is a module, a theme or a profile */
export function kindOf(info: PhpArray, extensions: string[]): string {
	if (extensions.includes('profile')) return 'profile';
	if (extensions.includes('module')) return 'module';
	for (const key of ['engine', 'regions', 'stylesheets', 'base theme']) {
		if (isSet(info, key)) return 'theme';
	}
	return 'module';
}

/** cuts the version constraint off a dependency, so `views (>=3.0)` reads `views` */
export function dependencyName(dependency: string): string {
	const name = (dependency.split('(')[0] as string).replace(PHP_TRIM, '');
	const parts = name.split(':');
	return (parts[parts.length - 1] as string).replace(PHP_TRIM, '');
}

/** gives the alias to an entry file of a moved module, such as `views_ui.module`; any other file keeps its name */
function entryFile(file: string, legacy: string, alias: string): string {
	const base = file.slice(file.lastIndexOf('/') + 1);
	const dot = base.lastIndexOf('.');
	const extension = dot === -1 ? '' : base.slice(dot + 1);
	if (file !== `${legacy}.${extension}` || !ENTRY.includes(extension)) return file;
	return `${alias}.${extension}`;
}

/** converts one parsed info array; `aliases` maps the moved Drupal 7 names, `machineName` is the module's own name */
export function convertInfo(
	info: PhpArray,
	type: string,
	aliases: ReadonlyMap<string, string> = new Map(),
	machineName = ''
): InfoConversion {
	const dropped: string[] = [];
	const out: PhpArray = new Map<PhpKey, PhpValue>([['type', type]]);
	for (const key of KEPT) {
		if (isSet(info, key)) out.set(key, info.get(key) as PhpValue);
	}
	for (const [key, value] of info) {
		const setAside = typeof key === 'string' && SET_ASIDE.has(key);
		const empty = value instanceof Map && value.size === 0;
		if (!isSet(out, key) && !setAside && !empty) out.set(key, value);
	}
	if (!out.has('name')) out.set('name', 'Converted extension');
	// Drupal 7 allowed a theme with no base theme and no key; Drupal 11 refuses the missing key
	if (type === 'theme' && !out.has('base theme')) out.set('base theme', false);

	const dependencies: string[] = [];
	const declared = info.get('dependencies');
	if (isSet(info, 'dependencies') && declared instanceof Map) {
		for (const dependency of declared.values()) {
			const found = dependencyName(phpString(dependency));
			if (REMOVED.has(found)) {
				dropped.push(`dependencies: ${found}`);
				continue;
			}
			const renamed = RENAMED.get(found) ?? found;
			const name = aliases.get(renamed) ?? renamed;
			if (!dependencies.includes(name)) dependencies.push(name);
		}
	}
	for (const name of ADDED_DEPENDENCIES.get(machineName) ?? []) {
		if (!dependencies.includes(name)) dependencies.push(name);
	}
	if (dependencies.length > 0) out.set('dependencies', list(dependencies));

	const alias = aliases.get(machineName);
	const files = out.get('files');
	if (alias !== undefined && isSet(out, 'files') && files instanceof Map) {
		const mapped: PhpArray = new Map();
		for (const [key, file] of files) {
			// PHP's strict types throw a TypeError for a non-string file entry
			if (typeof file !== 'string') throw new TypeError('files entry is not a string');
			mapped.set(key, entryFile(file, machineName, alias));
		}
		out.set('files', mapped);
	}

	for (const key of ['stylesheets', 'scripts']) {
		if (isSet(info, key)) dropped.push(key);
	}
	return { info: out, dropped };
}

/** writes an info array as YAML; string values are single quoted, keys, booleans and integers are plain */
export function toYaml(info: PhpArray): string {
	return emit(info, 0);
}

function emit(value: PhpArray, depth: number): string {
	const pad = '  '.repeat(depth);
	const asList = isList(value);
	let out = '';
	for (const [key, item] of value) {
		if (item instanceof Map) {
			out += `${pad}${mappingKey(String(key))}:\n${emit(item, depth + 1)}`;
		} else if (asList) {
			out += `${pad}- ${scalar(item)}\n`;
		} else {
			out += `${pad}${mappingKey(String(key))}: ${scalar(item)}\n`;
		}
	}
	return out;
}

// core finds an extension by matching an unquoted `type:` line, so a quoted key hides it
function mappingKey(key: string): string {
	const plain =
		/^[A-Za-z_](?:[A-Za-z0-9_ .-]*[A-Za-z0-9_.-])?$/.test(key) &&
		!['true', 'false', 'null', 'yes', 'no', 'on', 'off'].includes(key.toLowerCase());
	return plain ? key : scalar(key);
}

function scalar(value: PhpValue): string {
	if (typeof value === 'boolean') return value ? 'true' : 'false';
	if (typeof value === 'number') return String(value);
	return `'${phpString(value)
		.replace(/[\r\n]/g, ' ')
		.replace(/'/g, "''")}'`;
}

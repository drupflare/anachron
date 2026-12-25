/**
 * Adds the `config_export` key that a Drupal 8 alpha configuration entity annotation lacked.
 *
 * This is the delivery-time form of the PHP `LegacyConfigExportRewriter`. The key lists the mapping
 * keys of the schema entry `MODULE.PREFIX.*`, in schema order, and goes on the `config_prefix`
 * line, so no line is added. The port works on byte strings, one char per byte, as PHP does: the
 * line split and the trims use PHP's character sets, not JavaScript's, and a byte 0x85 in the
 * schema ends a line, as PCRE's `\R` does without UTF mode. Pass a UTF-8 text as its bytes, read
 * as latin1; `tests/ts/legacy-config-export.test.ts` holds this port to the PHP class.
 *
 * @module
 */

// PHP's trim set; ltrim and rtrim use it too, and it leaves out \f
const TRIM = ' \t\n\r\0\x0B';
const LINE_BREAK = /\r\n|[\n\v\f\r\x85]/;
const WS = '[ \\t\\n\\r\\f\\v]';

/** rewrites the annotation of a PHP source against the text of its module's schema files */
export function rewriteConfigExport(code: string, schema: string): string {
	if (!code.includes('@ConfigEntityType(')) return code;
	const module = moduleOf(code);
	if (module === undefined) return code;
	const annotation = annotationOf(code);
	if (annotation === undefined || annotation.text.includes('config_export')) return code;
	const prefix = new RegExp(`config_prefix${WS}*=${WS}*"([^"]+)"`).exec(annotation.text);
	if (prefix === null) return code;
	const name = prefix[1] as string;
	const keys = mappingKeys(schema, `${module}.${name}.*`);
	if (keys.length === 0) return code;
	const list = keys.map((key) => `"${key}"`).join(', ');
	const edited = annotation.text.replace(
		new RegExp(`config_prefix${WS}*=${WS}*"${escapeRegExp(name)}"`),
		(found) => `config_export = {${list}}, ${found}`
	);
	return (
		code.slice(0, annotation.at) + edited + code.slice(annotation.at + annotation.text.length)
	);
}

/** the module a class belongs to, from a `namespace Drupal\MODULE\...` line */
function moduleOf(code: string): string | undefined {
	return new RegExp(`(?:^|\\n)namespace${WS}+Drupal\\\\([a-z0-9_]+)\\\\`).exec(code)?.[1];
}

/** the text of the `@ConfigEntityType(...)` annotation and the offset it starts at */
function annotationOf(code: string): { text: string; at: number } | undefined {
	const start = code.indexOf('@ConfigEntityType(');
	if (start < 0) return undefined;
	let depth = 0;
	for (let i = start + '@ConfigEntityType'.length; i < code.length; i++) {
		if (code[i] === '(') depth++;
		else if (code[i] === ')' && --depth === 0) {
			return { text: code.slice(start, i + 1), at: start };
		}
	}
	return undefined;
}

/** the keys of the `mapping` of one schema entry, in file order; none when the entry is missing */
function mappingKeys(schema: string, name: string): string[] {
	let inEntry = false;
	let inMapping = false;
	const keys: string[] = [];
	for (const line of schema.split(LINE_BREAK)) {
		if (trim(line) === '' || ltrim(line).startsWith('#')) continue;
		const indent = line.length - ltrim(line).length;
		if (indent === 0) {
			if (inEntry) break;
			inEntry = trim(rtrim(line), ':\'"') === name;
			continue;
		}
		if (!inEntry) continue;
		if (indent === 2) {
			inMapping = rtrim(line) === '  mapping:';
		} else if (inMapping && indent === 4) {
			const key = new RegExp(`^${WS}+([A-Za-z0-9_]+):`).exec(line);
			if (key) keys.push(key[1] as string);
		}
	}
	return keys;
}

function ltrim(text: string, chars = TRIM): string {
	let i = 0;
	while (i < text.length && chars.includes(text[i] as string)) i++;
	return text.slice(i);
}

function rtrim(text: string, chars = TRIM): string {
	let j = text.length;
	while (j > 0 && chars.includes(text[j - 1] as string)) j--;
	return text.slice(0, j);
}

function trim(text: string, chars = TRIM): string {
	return rtrim(ltrim(text, chars), chars);
}

function escapeRegExp(text: string): string {
	return text.replace(/[.*+?^${}()|[\]\\/]/g, '\\$&');
}

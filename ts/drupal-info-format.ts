/**
 * Parses a Drupal 7 `.info` file the way `drupal_parse_info_format()` does.
 *
 * PHP arrays are modelled as ordered maps, so a numeric key becomes an integer key as it does in
 * PHP, `key[]` appends, and `key[sub]` nests. The source is bytes: read it as latin1, one character
 * per byte, so the regular expressions see what PHP's PCRE sees. Only `true`, `false` and `null`
 * (any case) are read as values, because PHP defines those names as constants; any other constant
 * name in a value stays a string, since this port has no runtime constant table.
 *
 * @module
 */

/** an array key: PHP keeps an integer-like string as an integer */
export type PhpKey = string | number;

/** a PHP value as the info parser and the converter see it */
export type PhpValue = string | number | boolean | null | PhpArray;

/** an ordered PHP array */
export type PhpArray = Map<PhpKey, PhpValue>;

const KEY_INT = /^(?:0|-?[1-9]\d*)$/;
const CONSTANTS = new Map<string, boolean | null>([
	['true', true],
	['false', false],
	['null', null]
]);
// the same pattern as drupal_parse_info_format(), with its `x` and `m` flags written out
const LINE =
	/(?:^|(?<=\n))[ \t\n\v\f\r]*((?:[^=;[\]]|\[[^[\]]*\])+?)[ \t\n\v\f\r]*=[ \t\n\v\f\r]*(?:("(?:[^"]|(?<=\\)")*")|('(?:[^']|(?<=\\)')*')|([^\r\n]*?))[ \t\n\v\f\r]*(?=\n|$)/g;

/** the key PHP stores for a string key */
export function phpKey(key: string): PhpKey {
	return KEY_INT.test(key) && Number.isSafeInteger(Number(key)) ? Number(key) : key;
}

/** PHP's stripslashes(): a backslash escapes the next byte, `\0` is a NUL, a trailing backslash goes */
export function stripslashes(text: string): string {
	let out = '';
	for (let i = 0; i < text.length; i++) {
		const c = text[i] as string;
		if (c !== '\\') {
			out += c;
		} else if (i + 1 < text.length) {
			const next = text[i + 1] as string;
			out += next === '0' ? '\0' : next;
			i++;
		}
	}
	return out;
}

/** parses the text of a `.info` file into the array drupal_parse_info_format() returns */
export function parseInfoFormat(data: string): PhpArray {
	const info: PhpArray = new Map();
	for (const match of data.matchAll(LINE)) {
		const key = match[1] as string;
		const quoted = stripslashes((match[2] ?? '').slice(1, -1));
		const single = stripslashes((match[3] ?? '').slice(1, -1));
		let value: PhpValue = quoted + single + (match[4] ?? '');

		const keys = key.replace(/\]+$/, '').split(/\]?\[/);
		const last = keys.pop() as string;
		let parent = info;
		for (const part of keys) {
			const at = part === '' ? parent.size : phpKey(part);
			if (!(parent.get(at) instanceof Map)) parent.set(at, new Map());
			parent = parent.get(at) as PhpArray;
		}

		if (/^\w+$/.test(value) && CONSTANTS.has(value.toLowerCase())) {
			value = CONSTANTS.get(value.toLowerCase()) as boolean | null;
		}
		parent.set(last === '' ? parent.size : phpKey(last), value);
	}
	return info;
}

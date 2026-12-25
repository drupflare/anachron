/**
 * Wraps every procedural `hook_hook_info` implementation so its answer has the shape Drupal 11 reads.
 *
 * This is the delivery-time form of the PHP `HookInfoRewriter`. A top-level function named
 * `NAME_hook_info` is renamed with a suffix, and a wrapper under the old name passes its answer
 * through `LegacyHookInfo::normalise()`. A by-reference function is not renamed, as PHP 8.5 reads
 * the `&` as its own token. `tests/ts/legacy-hook-info.test.ts` holds this port to the PHP class
 * byte for byte.
 *
 * @module
 */
import { type PhpToken, tokenize } from './php-tokens.js';

/** suffix of the renamed original */
export const HOOK_INFO_SUFFIX = '_unnormalised';

const NAME = /^[A-Za-z0-9_]+_hook_info$/;

/** rewrites each top-level `NAME_hook_info` function of a PHP source, or returns it unchanged */
export function rewriteHookInfo(source: string): string {
	if (!source.includes('_hook_info')) return source;
	const tokens = tokenize(source);
	let depth = 0;
	const rename = new Map<number, string>();
	tokens.forEach((token, index) => {
		if (
			token.t === '{' ||
			token.t === 'T_CURLY_OPEN' ||
			token.t === 'T_DOLLAR_OPEN_CURLY_BRACES'
		) {
			depth++;
		} else if (token.t === '}') {
			depth--;
		} else if (token.t === 'T_FUNCTION' && depth === 0) {
			const name = nameAfter(tokens, index);
			const text = name === undefined ? undefined : tokens[name]?.s;
			if (name !== undefined && text !== undefined && NAME.test(text)) rename.set(name, text);
		}
	});
	if (rename.size === 0) return source;

	let out = tokens
		.map((token, index) => token.s + (rename.has(index) ? HOOK_INFO_SUFFIX : ''))
		.join('');
	const last = tokens[tokens.length - 1];
	if (last?.t === 'T_CLOSE_TAG' || last?.t === 'T_INLINE_HTML') out += '\n<?php\n';
	for (const name of rename.values()) {
		out +=
			`\nfunction ${name}() {\n` +
			`\treturn \\Drupflare\\Anachron\\Drupal\\Extension\\LegacyHookInfo::normalise(${name}${HOOK_INFO_SUFFIX}());\n}\n`;
	}
	return out;
}

/** the index of the function name after a `function` token, or undefined when it is not a plain name */
function nameAfter(tokens: PhpToken[], fn: number): number | undefined {
	for (let i = fn + 1; i < tokens.length; i++) {
		const t = tokens[i]?.t;
		if (t === 'T_WHITESPACE' || t === 'T_COMMENT' || t === 'T_DOC_COMMENT') continue;
		return t === 'T_STRING' ? i : undefined;
	}
	return undefined;
}

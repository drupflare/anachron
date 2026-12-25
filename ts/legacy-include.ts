/**
 * Replaces a require of a Drupal 7 core include with `true`: its functions are already defined.
 *
 * This is the delivery-time form of the PHP `LegacyIncludeRewriter`. A require or include whose
 * expression is `DRUPAL_ROOT . '/includes/NAME.inc'` (optionally wrapped in parentheses) for a
 * listed NAME becomes `true`, and the newlines the expression spanned stay. Only whitespace is
 * skipped between the tokens, so a comment there stops the match, as it does in PHP.
 * `tests/ts/legacy-include.test.ts` holds this port to the PHP class byte for byte.
 *
 * @module
 */
import { type PhpToken, tokenize } from './php-tokens.js';

const KEYWORDS = new Set(['require', 'require_once', 'include', 'include_once']);

// the Drupal 7 core includes whose functions anachron defines
const INCLUDES = new Set([
	'actions',
	'ajax',
	'bootstrap',
	'common',
	'database',
	'errors',
	'file',
	'file.mimetypes',
	'form',
	'image',
	'install',
	'install.core',
	'iso',
	'language',
	'locale',
	'mail',
	'menu',
	'module',
	'pager',
	'password',
	'path',
	'session',
	'tablesort',
	'theme',
	'token',
	'unicode',
	'utility'
]);

const INCLUDE_PATH = /^(["'])\/includes\/([a-z.]+)\.inc\1$/;

/** replaces each require or include of a Drupal 7 core include in a PHP source with `true` */
export function rewriteIncludes(source: string): string {
	const tokens = tokenize(source);
	const replace = new Map<number, string>();
	tokens.forEach((token, index) => {
		if (token.t !== 'T_KW' || !KEYWORDS.has(token.s.toLowerCase())) return;
		const end = matchEnd(tokens, index);
		if (end === undefined) return;
		let newlines = 0;
		for (let k = index; k <= end; k++) newlines += (tokens[k]?.s ?? '').split('\n').length - 1;
		replace.set(index, `true${'\n'.repeat(newlines)}`);
		for (let k = index + 1; k <= end; k++) replace.set(k, '');
	});
	if (replace.size === 0) return source;
	return tokens.map((token, index) => replace.get(index) ?? token.s).join('');
}

/** the index of the last token of a matching include after its keyword, or undefined */
function matchEnd(tokens: PhpToken[], keyword: number): number | undefined {
	let cursor = nextSignificant(tokens, keyword);
	const wrapped = tokens[cursor]?.t === '(';
	if (wrapped) cursor = nextSignificant(tokens, cursor);
	if (tokens[cursor]?.s !== 'DRUPAL_ROOT') return undefined;
	cursor = nextSignificant(tokens, cursor);
	if (tokens[cursor]?.t !== '.') return undefined;
	cursor = nextSignificant(tokens, cursor);
	const literal = tokens[cursor];
	if (literal === undefined || !isIncludeLiteral(literal)) return undefined;
	if (!wrapped) return cursor;
	cursor = nextSignificant(tokens, cursor);
	return tokens[cursor]?.t === ')' ? cursor : undefined;
}

/** a string literal naming a listed core include, as `/includes/NAME.inc` with no escapes */
function isIncludeLiteral(token: PhpToken): boolean {
	if (token.t !== 'T_CONSTANT_ENCAPSED_STRING') return false;
	const match = INCLUDE_PATH.exec(token.s);
	return match !== null && INCLUDES.has(match[2] ?? '');
}

/** the index of the next token that is not whitespace, or -1 at the end */
function nextSignificant(tokens: PhpToken[], index: number): number {
	for (let k = index + 1; k < tokens.length; k++) {
		if (tokens[k]?.t !== 'T_WHITESPACE') return k;
	}
	return -1;
}

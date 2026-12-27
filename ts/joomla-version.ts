/**
 * Makes a Joomla 3 package's installer and version checks pass on Joomla 6.
 *
 * This is the TypeScript port of the PHP `JoomlaVersion`. An installer script's
 * `$maximumJoomlaVersion` becomes `'99'`. In a package written for Joomla 3, a read of `JVERSION`
 * becomes `'3.10.12'`. In an installer script of a later package, `JVERSION` reads the running minor
 * release at patch 99 and `extension_loaded()` goes to a helper. `tests/ts/joomla-version.test.ts` holds this port to the PHP class byte for
 * byte.
 *
 * @module
 */
import { type PhpToken, tokenize } from './php-tokens.js';

/** the value the installer's maximum version becomes */
const MAXIMUM = "'99'";

/** the value a Joomla 3 package reads for `JVERSION` */
const JOOMLA_3 = "'3.10.12'";

/** what a later package's installer reads for `JVERSION` */
const INSTALLER_VERSION = '\\Drupflare\\Anachron\\Joomla\\Calls::installerVersion()';

/** the class a Joomla 3 package makes for `new JVersion` */
const JVERSION_CLASS = '\\Drupflare\\Anachron\\Joomla\\Legacy\\JVersion';

/** the call an installer makes instead of extension_loaded() */
const EXTENSION_LOADED = '\\Drupflare\\Anachron\\Joomla\\Calls::extensionLoaded';

/** token kinds that open a property declaration, besides `var` */
const MODIFIERS = new Set(['T_PUBLIC', 'T_PROTECTED', 'T_PRIVATE', 'T_STATIC']);

/** token kinds after which a `JVERSION` name is not a read of the constant */
const NOT_A_READ_AFTER = new Set([
	'T_OBJECT_OPERATOR',
	'T_NULLSAFE_OBJECT_OPERATOR',
	'T_DOUBLE_COLON',
	'T_FUNCTION',
	'T_CONST'
]);

/** tokens the scan steps over */
const SPACE = new Set(['T_WHITESPACE', 'T_COMMENT', 'T_DOC_COMMENT']);

/** rewrites the installer maximum version and, for a Joomla 3 package, the `JVERSION` reads */
export function rewriteJoomlaVersion(source: string, joomla3: boolean, installer = false): string {
	const tokens = tokenize(source);
	const replace = new Map<number, string>();
	tokens.forEach((token, index) => {
		if (token.t === 'T_VARIABLE' && token.s === '$maximumJoomlaVersion') {
			const value = maximumValue(tokens, index);
			if (value !== undefined) replace.set(value, MAXIMUM);
			return;
		}
		const version = token.t === 'T_STRING' && token.s === 'JVERSION' && isRead(tokens, index);
		if (joomla3 && version) {
			replace.set(index, JOOMLA_3);
			return;
		}
		if (
			joomla3 &&
			(token.t === 'T_STRING' || token.t === 'T_NAME_FULLY_QUALIFIED') &&
			asciiLower(token.s.replace(/^\\+/, '')) === 'jversion' &&
			isMade(tokens, index)
		) {
			replace.set(index, JVERSION_CLASS);
			return;
		}
		if (!installer) return;
		if (version && !isDeclaredValue(tokens, index)) {
			replace.set(index, INSTALLER_VERSION);
		} else if (
			(token.t === 'T_STRING' || token.t === 'T_NAME_FULLY_QUALIFIED') &&
			asciiLower(token.s.replace(/^\\+/, '')) === 'extension_loaded' &&
			isCall(tokens, index)
		) {
			replace.set(index, EXTENSION_LOADED);
		}
	});
	if (replace.size === 0) return source;
	return tokens.map((token, index) => replace.get(index) ?? token.s).join('');
}

/** the string literal a property declaration of `$maximumJoomlaVersion` assigns, if any */
function maximumValue(tokens: PhpToken[], variable: number): number | undefined {
	const modifier = previousSignificant(tokens, variable);
	if (modifier === undefined || !isModifier(tokens[modifier])) return undefined;
	const equals = nextSignificant(tokens, variable);
	if (equals === undefined || tokens[equals]?.t !== '=') return undefined;
	const value = nextSignificant(tokens, equals);
	if (value === undefined || tokens[value]?.t !== 'T_CONSTANT_ENCAPSED_STRING') return undefined;
	return value;
}

/** checks whether a name follows `new` */
function isMade(tokens: PhpToken[], name: number): boolean {
	const before = previousSignificant(tokens, name);
	return before !== undefined && tokens[before]?.t === 'T_NEW';
}

/** checks whether a `JVERSION` name is a read of the constant */
function isRead(tokens: PhpToken[], name: number): boolean {
	const before = previousSignificant(tokens, name);
	const after = nextSignificant(tokens, name);
	if (after !== undefined && tokens[after]?.t === '(') return false;
	return before === undefined || !NOT_A_READ_AFTER.has(tokens[before]?.t ?? '');
}

/** checks whether a name is a property's declared value, where a call is not allowed */
function isDeclaredValue(tokens: PhpToken[], name: number): boolean {
	const equals = previousSignificant(tokens, name);
	if (equals === undefined || tokens[equals]?.t !== '=') return false;
	const variable = previousSignificant(tokens, equals);
	if (variable === undefined) return false;
	const modifier = previousSignificant(tokens, variable);
	return modifier !== undefined && isModifier(tokens[modifier]);
}

/** checks whether a name opens a call of a plain function */
function isCall(tokens: PhpToken[], name: number): boolean {
	const before = previousSignificant(tokens, name);
	const after = nextSignificant(tokens, name);
	if (after === undefined || tokens[after]?.t !== '(') return false;
	return before === undefined || !NOT_A_READ_AFTER.has(tokens[before]?.t ?? '');
}

/** checks whether a token opens a property declaration */
function isModifier(token: PhpToken | undefined): boolean {
	if (token === undefined) return false;
	if (MODIFIERS.has(token.t)) return true;
	return token.t === 'T_KW' && asciiLower(token.s) === 'var';
}

/** the next token that is not whitespace or a comment */
function nextSignificant(tokens: PhpToken[], from: number): number | undefined {
	for (let at = from + 1; at < tokens.length; at++) {
		if (!SPACE.has(tokens[at]?.t ?? '')) return at;
	}
	return undefined;
}

/** the token before an index that is not whitespace or a comment */
function previousSignificant(tokens: PhpToken[], from: number): number | undefined {
	for (let at = from - 1; at >= 0; at--) {
		if (!SPACE.has(tokens[at]?.t ?? '')) return at;
	}
	return undefined;
}

/** lowercases ASCII letters only, as PHP's strtolower does */
function asciiLower(text: string): string {
	return text.replace(/[A-Z]/g, (c) => c.toLowerCase());
}

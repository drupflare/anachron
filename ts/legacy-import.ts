/**
 * Points the imports and fully qualified names of removed Drupal 8 and Symfony 4 classes at their
 * replacements.
 *
 * This is the delivery-time form of the PHP `LegacyImportRewriter`. An import without an alias gets
 * ` as <ShortName>`, so later references in the file still resolve. A source that declares a class
 * with a replaced short name is returned unchanged and refused. Each replacement stays on its line.
 * `tests/ts/legacy-import.test.ts` holds this port to the PHP class byte for byte.
 *
 * @module
 */
import { type PhpToken, tokenize } from './php-tokens.js';

/** a source that was left as written, with the line it is on and why */
export type ImportRefused = { line: number; reason: string };

/** the rewritten source and the refusals */
export type ImportResult = { code: string; refused: ImportRefused[] };

const EVENTS = 'Symfony\\Component\\HttpKernel\\Event\\';

// a Map, so a name such as `constructor` is not read from Object.prototype
const REPLACEMENTS = new Map<string, string>([
	['Drupal\\Component\\Utility\\Unicode', 'Drupflare\\Anachron\\Drupal\\Compat\\Unicode'],
	[
		'Drupal\\Component\\Plugin\\ConfigurablePluginInterface',
		'Drupal\\Component\\Plugin\\ConfigurableInterface'
	],
	[
		'Drupal\\Core\\Form\\ConfigFormBase',
		'Drupflare\\Anachron\\Drupal\\Form\\LegacyConfigFormBase'
	],
	[`${EVENTS}FilterControllerEvent`, `${EVENTS}ControllerEvent`],
	[`${EVENTS}FilterControllerArgumentsEvent`, `${EVENTS}ControllerArgumentsEvent`],
	[`${EVENTS}GetResponseEvent`, `${EVENTS}RequestEvent`],
	[`${EVENTS}FilterResponseEvent`, `${EVENTS}ResponseEvent`],
	[`${EVENTS}GetResponseForControllerResultEvent`, `${EVENTS}ViewEvent`],
	[`${EVENTS}GetResponseForExceptionEvent`, `${EVENTS}ExceptionEvent`],
	[`${EVENTS}PostResponseEvent`, `${EVENTS}TerminateEvent`]
]);

const SHORT_NAMES = new Set([...REPLACEMENTS.keys()].map(shortName));
const SKIP = new Set(['T_WHITESPACE', 'T_COMMENT', 'T_DOC_COMMENT']);
const NAME_TYPES = new Set(['T_STRING', 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED']);

/** rewrites the imports and fully qualified names of the replaced classes in a PHP source */
export function rewriteImports(source: string): ImportResult {
	const tokens = tokenize(source);
	const declared = declaredClass(tokens);
	if (declared !== undefined) return { code: source, refused: [declared] };

	const replace = new Map<number, string>();
	tokens.forEach((token, index) => {
		if (token.t === 'T_USE') {
			rewriteImport(tokens, index, replace);
		} else if (token.t === 'T_NAME_FULLY_QUALIFIED' && !replace.has(index)) {
			const target = REPLACEMENTS.get(token.s.slice(1));
			if (target !== undefined) replace.set(index, `\\${target}`);
		}
	});
	if (replace.size === 0) return { code: source, refused: [] };
	const code = tokens.map((token, index) => replace.get(index) ?? token.s).join('');
	return { code, refused: [] };
}

/** rewrites the names of one `use` statement that imports a replaced class */
function rewriteImport(tokens: PhpToken[], use: number, replace: Map<number, string>): void {
	let start = nextSignificant(tokens, use);
	if (tokens[start]?.t === 'T_FUNCTION' || tokens[start]?.t === 'T_CONST') {
		start = nextSignificant(tokens, start);
	}
	const first = tokens[start];
	if (first === undefined || !NAME_TYPES.has(first.t)) return;
	for (let i = start; i < tokens.length && tokens[i]?.t !== ';'; i++) {
		const token = tokens[i];
		if (token?.t !== 'T_NAME_QUALIFIED' && token?.t !== 'T_NAME_FULLY_QUALIFIED') continue;
		const name = token.s.replace(/^\\+/, '');
		const replacement = REPLACEMENTS.get(name);
		if (replacement === undefined) continue;
		const aliased = tokens[nextSignificant(tokens, i)]?.t === 'T_AS';
		replace.set(i, aliased ? replacement : `${replacement} as ${shortName(name)}`);
	}
}

/** the first class declared with the short name of a replaced class, if any */
function declaredClass(tokens: PhpToken[]): ImportRefused | undefined {
	for (let index = 0; index < tokens.length; index++) {
		const token = tokens[index];
		if (token?.t !== 'T_CLASS') continue;
		const name = tokens[nextSignificant(tokens, index)];
		if (name?.t === 'T_STRING' && SHORT_NAMES.has(name.s)) {
			return { line: token.line, reason: `declares its own class ${name.s}` };
		}
	}
	return undefined;
}

/** the index of the next token that is not whitespace or a comment, or -1 at the end */
function nextSignificant(tokens: PhpToken[], index: number): number {
	for (let k = index + 1; k < tokens.length; k++) {
		if (!SKIP.has(tokens[k]?.t ?? '')) return k;
	}
	return -1;
}

function shortName(name: string): string {
	return name.slice(name.lastIndexOf('\\') + 1);
}

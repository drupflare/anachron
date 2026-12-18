/**
 * Points a service override at `callable_resolver` where core now types the argument.
 *
 * This is the delivery-time form of the PHP `LegacyServiceRewriter`. A PHP source that names a ruled
 * service id as a quoted string has every `new Reference('controller_resolver')` changed, so the
 * rule applies to the whole file. A services YAML text is read block by block: inside the
 * `arguments` of a ruled service each reference is swapped, and a reference anywhere else in that
 * block is refused. Each rewrite keeps every line where it was. The PHP class is the reference;
 * `tests/ts/service-drift.test.ts` holds this port to its output byte for byte.
 *
 * @module
 */
import { type PhpToken, tokenize } from './php-tokens.js';

/** one reference that was left as written, with the line it is on and why */
export type ServiceDriftRefused = { line: number; reason: string };

/** the rewritten source and the references that stayed */
export type ServiceDriftResult = { code: string; refused: ServiceDriftRefused[] };

// a Map, so an id such as `constructor` is not read from Object.prototype
const RULES = new Map<string, Map<string, string>>([
	['menu.link_tree', new Map([['controller_resolver', 'callable_resolver']])]
]);

const SKIP = new Set(['T_WHITESPACE', 'T_COMMENT', 'T_DOC_COMMENT']);
const CLASS_NAMES = new Set(['T_STRING', 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED']);

/** rewrites the `Reference` arguments of a PHP source that names a ruled service id */
export function rewriteServicePhp(source: string): ServiceDriftResult {
	const tokens = tokenize(source);
	const map = new Map<string, string>();
	for (const token of tokens) {
		if (token.t !== 'T_CONSTANT_ENCAPSED_STRING') continue;
		for (const [from, to] of RULES.get(token.s.slice(1, -1)) ?? []) map.set(from, to);
	}
	if (map.size === 0) return { code: source, refused: [] };

	const refused: ServiceDriftRefused[] = [];
	const replace = new Map<number, string>();
	tokens.forEach((token, index) => {
		if (token.t !== 'T_NEW') return;
		const name = nextSignificant(tokens, index);
		const cls = tokens[name];
		if (cls === undefined || !isReferenceClass(cls)) return;
		const open = nextSignificant(tokens, name);
		if (tokens[open]?.t !== '(') return;
		const argIndex = nextSignificant(tokens, open);
		const arg = tokens[argIndex];
		if (arg === undefined || arg.t !== 'T_CONSTANT_ENCAPSED_STRING') {
			refused.push({
				line: token.line,
				reason: 'the reference argument is not a string literal'
			});
			return;
		}
		const to = map.get(arg.s.slice(1, -1));
		if (to !== undefined) replace.set(argIndex, `${arg.s[0]}${to}${arg.s[0]}`);
	});
	if (replace.size === 0) return { code: source, refused };

	const code = tokens.map((token, index) => replace.get(index) ?? token.s).join('');
	return { code, refused };
}

/** rewrites the arguments of a ruled service in a `*.services.yml` text */
export function rewriteServiceYaml(source: string): ServiceDriftResult {
	const lines = source.split('\n');
	const refused: ServiceDriftRefused[] = [];
	let rule: Map<string, string> | null = null;
	let service = 0;
	let args: number | null = null;
	for (let index = 0; index < lines.length; index++) {
		let line = lines[index] ?? '';
		if (/^\s*(#|$)/.test(line)) continue;
		const indent = (/^\s*/.exec(line)?.[0] ?? '').length;
		if (rule !== null && indent <= service) {
			rule = null;
			args = null;
		}
		if (rule === null) {
			for (const [id, candidate] of RULES) {
				const key = new RegExp(`^(\\s*)(["']?)${escapeRegExp(id)}\\2\\s*:`);
				const match = key.exec(line);
				if (match) {
					rule = candidate;
					service = (match[1] ?? '').length;
					break;
				}
			}
			continue;
		}
		let inArguments =
			args !== null && (indent > args || (indent === args && /^\s*-/.test(line)));
		if (!inArguments) args = null;
		if (!inArguments) {
			const key = /^(\s*)arguments\s*:/.exec(line);
			if (key) {
				args = (key[1] ?? '').length;
				inArguments = true;
			}
		}
		for (const [from, to] of rule) {
			const pattern = `(["']?)@${escapeRegExp(from)}\\b\\1`;
			if (!new RegExp(pattern).test(line)) continue;
			if (inArguments) {
				line = line.replace(new RegExp(pattern, 'g'), `$1@${to}$1`);
			} else {
				refused.push({
					line: index + 1,
					reason: 'the reference is outside the service arguments'
				});
			}
		}
		lines[index] = line;
	}
	return { code: lines.join('\n'), refused };
}

/** a name whose last segment is `Reference`, with or without a leading backslash */
function isReferenceClass(token: PhpToken): boolean {
	if (!CLASS_NAMES.has(token.t)) return false;
	const name = token.s.toLowerCase();
	return name === 'reference' || name.endsWith('\\reference');
}

/** the index of the next token that is not whitespace or a comment, or -1 at the end */
function nextSignificant(tokens: PhpToken[], index: number): number {
	for (let k = index + 1; k < tokens.length; k++) {
		if (!SKIP.has(tokens[k]?.t ?? '')) return k;
	}
	return -1;
}

function escapeRegExp(text: string): string {
	return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

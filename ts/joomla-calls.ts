/**
 * Sends the database methods Joomla 6 removed to `Drupflare\Anachron\Joomla\Calls`.
 *
 * This is the TypeScript port of the PHP `CallRewriter`. `$db->query($sql)` becomes
 * `\Drupflare\Anachron\Joomla\Calls::query($db, $sql)`. A bare `$this`, `self`, `static` or `parent`
 * receiver, a chain after `new`, a nullsafe `?->` call, a call that opens a string's braces, and a
 * first-class callable `->query(...)` stay as written. `tests/ts/joomla-calls.test.ts` holds this
 * port to the PHP class byte for byte.
 *
 * @module
 */
import { type PhpToken, tokenize } from './php-tokens.js';

/** the removed methods by lowercase name, with the spelling the helper uses */
const METHODS = new Map<string, string>([
	['query', 'query'],
	['geterrormsg', 'getErrorMsg'],
	['geterrornum', 'getErrorNum'],
	['namequote', 'nameQuote'],
	['stderr', 'stderr'],
	['getescaped', 'getEscaped'],
	['loadresultarray', 'loadResultArray'],
	['issite', 'isSite'],
	['isadmin', 'isAdmin']
]);

/**
 * static calls to instance methods by lowercase class and method, with whether the call moves only
 * when it passes arguments; a plugin's own `JPlugin::loadLanguage()` is a parent call and stays
 */
const STATICS = new Map<string, Map<string, boolean>>([
	['jplugin', new Map([['loadlanguage', true]])],
	['jsite', new Map([['getmenu', false]])],
	['jfilterinput', new Map([['clean', true]])]
]);

/** token kinds a receiver chain can hold as one of its names */
const NAMES = new Set([
	'T_STRING',
	'T_VARIABLE',
	'T_STATIC',
	'T_NAME_QUALIFIED',
	'T_NAME_FULLY_QUALIFIED',
	'T_NAME_RELATIVE'
]);

/** token kinds that join one part of a receiver chain to the next */
const CONNECTORS = new Set(['T_OBJECT_OPERATOR', 'T_NULLSAFE_OBJECT_OPERATOR', 'T_DOUBLE_COLON']);

/** tokens after which a chain stays as written */
const NOT_RECEIVER_AFTER = new Set(['T_NEW', 'T_CURLY_OPEN', 'T_DOLLAR_OPEN_CURLY_BRACES']);

/** receivers that stay as written, lowercase */
const BARE = ['$this', 'self', 'static', 'parent'];

/** tokens the scan steps over */
const SPACE = new Set(['T_WHITESPACE', 'T_COMMENT', 'T_DOC_COMMENT']);

/** one call to a removed method: the chain's first and last token, the parentheses, the method */
type Site = { start: number; last: number; open: number; close: number; method: string };

/** rewrites every call to a removed method in a PHP source */
export function rewriteCalls(source: string): string {
	const tokens = tokenize(source);
	const renamed = renameSetDocument(tokens);
	const moved = moveStaticCalls(tokens);
	const sites = findSites(tokens);
	if (sites.size === 0 && !renamed && !moved) return source;
	return render(tokens, sites, 0, tokens.length);
}

/**
 * renames a view's own zero-argument `setDocument()` and the calls to it, since Joomla 6 declares a
 * public `setDocument(Document)` that such a view cannot override
 */
function renameSetDocument(tokens: PhpToken[]): boolean {
	let renamed = false;
	tokens.forEach((token, at) => {
		if (token.t !== 'T_STRING' || asciiLower(token.s) !== 'setdocument') return;
		const open = nextSignificant(tokens, at);
		const close = open === undefined ? undefined : nextSignificant(tokens, open);
		if (open === undefined || close === undefined) return;
		if (tokens[open]?.t !== '(' || tokens[close]?.t !== ')') return;
		const before = previousSignificant(tokens, at);
		if (before === undefined) return;
		let own = tokens[before]?.t === 'T_FUNCTION';
		if (tokens[before]?.t === 'T_OBJECT_OPERATOR') {
			const object = previousSignificant(tokens, before);
			own = object !== undefined && tokens[object]?.s === '$this';
		}
		if (own) {
			token.s = 'anachronSetDocument';
			renamed = true;
		}
	});
	return renamed;
}

/** sends the static calls in STATICS to `Calls`, since PHP 8 refuses them on an instance method */
function moveStaticCalls(tokens: PhpToken[]): boolean {
	let moved = false;
	tokens.forEach((token, at) => {
		if (token.t !== 'T_DOUBLE_COLON') return;
		const scope = previousSignificant(tokens, at);
		const name = nextSignificant(tokens, at);
		const open = name === undefined ? undefined : nextSignificant(tokens, name);
		const first = open === undefined ? undefined : nextSignificant(tokens, open);
		if (scope === undefined || name === undefined || open === undefined) return;
		if (first === undefined || tokens[open]?.t !== '(') return;
		const target = tokens[scope];
		if (target === undefined) return;
		const methods = STATICS.get(asciiLower(target.s.replace(/^\\+/, '')));
		const needsArgs = methods?.get(asciiLower(tokens[name]?.s ?? ''));
		if (needsArgs === undefined || (needsArgs && tokens[first]?.t === ')')) return;
		target.s = '\\Drupflare\\Anachron\\Joomla\\Calls';
		moved = true;
	});
	return moved;
}

/** finds each call to a removed method, keyed by the index of its receiver's first token */
function findSites(tokens: PhpToken[]): Map<number, Site[]> {
	const sites = new Map<number, Site[]>();
	tokens.forEach((token, arrow) => {
		if (token.t !== 'T_OBJECT_OPERATOR') return;
		const name = nextSignificant(tokens, arrow);
		if (name === undefined || tokens[name]?.t !== 'T_STRING') return;
		const method = METHODS.get(asciiLower(tokens[name].s));
		if (method === undefined) return;
		const open = nextSignificant(tokens, name);
		if (open === undefined || tokens[open]?.t !== '(') return;
		const close = closingParen(tokens, open);
		if (close === undefined || isFirstClass(tokens, open, close)) return;
		const last = previousSignificant(tokens, arrow);
		if (last === undefined) return;
		const start = receiverStart(tokens, last);
		if (start === undefined) return;
		if (start === last && BARE.includes(asciiLower(tokens[last]?.s ?? ''))) return;
		const before = previousSignificant(tokens, start);
		if (before !== undefined && NOT_RECEIVER_AFTER.has(tokens[before]?.t ?? '')) return;
		const list = sites.get(start) ?? [];
		list.push({ start, last, open, close, method });
		sites.set(start, list);
	});
	return sites;
}

/** writes the tokens from one index up to another, with each outermost call among them replaced */
function render(tokens: PhpToken[], sites: Map<number, Site[]>, from: number, to: number): string {
	let out = '';
	let at = from;
	while (at < to) {
		const site = outermost(sites, at, to);
		if (site === undefined) {
			out += tokens[at]?.s ?? '';
			at++;
			continue;
		}
		let newlines = '';
		for (let gap = site.last + 1; gap <= site.open; gap++) {
			newlines += '\n'.repeat((tokens[gap]?.s.match(/\n/g) ?? []).length);
		}
		const args = render(tokens, sites, site.open + 1, site.close);
		let separator = ', ';
		if (/^[ \t\r\n]*$/.test(args)) separator = '';
		else if (/^[ \t\r\n]/.test(args)) separator = ',';
		out +=
			'\\Drupflare\\Anachron\\Joomla\\Calls::' +
			site.method +
			'(' +
			render(tokens, sites, site.start, site.last + 1) +
			newlines +
			separator +
			args +
			')';
		at = site.close + 1;
	}
	return out;
}

/** picks the outermost site that starts on an index and ends before a bound */
function outermost(sites: Map<number, Site[]>, at: number, to: number): Site | undefined {
	let best: Site | undefined;
	for (const site of sites.get(at) ?? []) {
		if (site.close < to && (best === undefined || site.close > best.close)) best = site;
	}
	return best;
}

/**
 * finds the first token of the chain that ends at an index: variables, names, `->`, `?->` and `::`
 * members, the call and index groups after them, and a parenthesised group that starts the chain
 */
function receiverStart(tokens: PhpToken[], last: number): number | undefined {
	let at = last;
	let start = last;
	for (;;) {
		const token = tokens[at];
		if (token === undefined) return undefined;
		if (token.t === ')' || token.t === ']') {
			const open = openingOf(tokens, at);
			if (open === undefined) return undefined;
			start = open;
			const before = previousSignificant(tokens, open);
			if (before === undefined) return start;
			const prior = tokens[before];
			if (prior === undefined || (!isName(prior) && prior.t !== ')' && prior.t !== ']')) {
				return start;
			}
			at = before;
			continue;
		}
		if (!isName(token)) return undefined;
		start = at;
		const before = previousSignificant(tokens, at);
		if (before === undefined || !CONNECTORS.has(tokens[before]?.t ?? '')) return start;
		const next = previousSignificant(tokens, before);
		if (next === undefined) return undefined;
		at = next;
	}
}

/** finds the parenthesis that closes the group opened at an index */
function closingParen(tokens: PhpToken[], open: number): number | undefined {
	let depth = 0;
	for (let at = open; at < tokens.length; at++) {
		if (tokens[at]?.t === '(') depth++;
		else if (tokens[at]?.t === ')' && --depth === 0) return at;
	}
	return undefined;
}

/** finds the group opener a closing parenthesis or bracket belongs to */
function openingOf(tokens: PhpToken[], close: number): number | undefined {
	const [open, shut] = tokens[close]?.t === ')' ? ['(', ')'] : ['[', ']'];
	let depth = 0;
	for (let at = close; at >= 0; at--) {
		if (tokens[at]?.t === shut) depth++;
		else if (tokens[at]?.t === open && --depth === 0) return at;
	}
	return undefined;
}

/** checks for `->query(...)`, which has no argument list to move */
function isFirstClass(tokens: PhpToken[], open: number, close: number): boolean {
	const first = nextSignificant(tokens, open);
	return (
		first !== undefined &&
		tokens[first]?.t === 'op' &&
		tokens[first]?.s === '...' &&
		nextSignificant(tokens, first) === close
	);
}

/** checks whether a token can be a name in a receiver chain */
function isName(token: PhpToken): boolean {
	return NAMES.has(token.t);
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

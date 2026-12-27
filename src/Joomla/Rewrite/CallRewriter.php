<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Rewrite;

use Drupflare\Anachron\Joomla\Calls;

/**
 * Sends the database methods Joomla 6 removed to `Drupflare\Anachron\Joomla\Calls`.
 *
 * `$db->query($sql)` becomes `\Drupflare\Anachron\Joomla\Calls::query($db, $sql)`. The receiver is
 * the whole chain before the arrow, so `$this->db->query()` and `JFactory::getDbo()->query()` move
 * intact. A bare `$this`, `self`, `static` or `parent` receiver stays as written, and so does a
 * chain after `new`, a nullsafe `?->` call, a call that opens a string's braces, and a first-class
 * callable `->query(...)`, which has no argument list to move. Newlines in the arrow and name are
 * kept, so the line count holds.
 */
final class CallRewriter
{
	/**
	 * The removed methods by lowercase name, with the spelling the helper uses.
	 */
	private const METHODS = [
		'query' => 'query',
		'geterrormsg' => 'getErrorMsg',
		'geterrornum' => 'getErrorNum',
		'namequote' => 'nameQuote',
		'stderr' => 'stderr',
		'getescaped' => 'getEscaped',
		'loadresultarray' => 'loadResultArray',
		'issite' => 'isSite',
		'isadmin' => 'isAdmin',
	];

	/**
	 * Static calls to instance methods, by lowercase class and method.
	 *
	 * The value says whether the call moves only when it passes arguments. A plugin's own
	 * `JPlugin::loadLanguage()` is a parent call and stays.
	 */
	private const STATICS = [
		'jplugin' => ['loadlanguage' => true],
		'jsite' => ['getmenu' => false],
		'jfilterinput' => ['clean' => true],
	];

	/**
	 * Token kinds a receiver chain can hold as one of its names.
	 */
	private const NAMES = [
		T_STRING,
		T_VARIABLE,
		T_STATIC,
		T_NAME_QUALIFIED,
		T_NAME_FULLY_QUALIFIED,
		T_NAME_RELATIVE,
	];

	/**
	 * Token kinds that join one part of a receiver chain to the next.
	 */
	private const CONNECTORS = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON];

	/**
	 * Tokens after which a chain stays as written.
	 *
	 * `new` takes the chain as its class, and a string's braces take it as part of the string.
	 */
	private const NOT_RECEIVER_AFTER = [T_NEW, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];

	/**
	 * Receivers that stay as written, lowercase.
	 */
	private const BARE = ['$this', 'self', 'static', 'parent'];

	/**
	 * Tokens the scan steps over.
	 */
	private const SPACE = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

	/**
	 * Rewrites every call to a removed method in a PHP source.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return string
	 *   The rewritten source, or the same string when no call matches.
	 */
	public function rewrite(string $code): string
	{
		$tokens = token_get_all($code);
		$renamed = $this->renameSetDocument($tokens);
		$moved = $this->moveStaticCalls($tokens);
		$sites = $this->sites($tokens);

		if ($sites === [] && !$renamed && !$moved) {
			return $code;
		}

		return $this->render($tokens, $sites, 0, count($tokens));
	}

	/**
	 * Renames a view's own zero-argument setDocument(), and the calls to it.
	 *
	 * Joomla 6 declares a public setDocument(Document) on its views, so a view that declares one with
	 * no parameter fatals on load.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list, edited in place.
	 *
	 * @return bool
	 *   True when anything was renamed.
	 */
	private function renameSetDocument(array &$tokens): bool
	{
		$renamed = false;

		foreach ($tokens as $at => $token) {
			if (
				!is_array($token) ||
				$token[0] !== T_STRING ||
				strtolower($token[1]) !== 'setdocument'
			) {
				continue;
			}

			$open = $this->next($tokens, $at);
			$close = $open === null ? null : $this->next($tokens, $open);

			if (
				$open === null ||
				$close === null ||
				$tokens[$open] !== '(' ||
				$tokens[$close] !== ')'
			) {
				continue;
			}

			$before = $this->previous($tokens, $at);
			$declares =
				$before !== null &&
				is_array($tokens[$before]) &&
				$tokens[$before][0] === T_FUNCTION;
			$object = null;

			if (
				$before !== null &&
				is_array($tokens[$before]) &&
				$tokens[$before][0] === T_OBJECT_OPERATOR
			) {
				$object = $this->previous($tokens, $before);
			}

			if ($declares || ($object !== null && self::text($tokens[$object]) === '$this')) {
				$tokens[$at][1] = 'anachronSetDocument';
				$renamed = true;
			}
		}

		return $renamed;
	}

	/**
	 * Sends the static calls in STATICS to `Calls`, since PHP 8 refuses them on an instance method.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list, edited in place.
	 *
	 * @return bool
	 *   True when anything moved.
	 */
	private function moveStaticCalls(array &$tokens): bool
	{
		$moved = false;

		foreach ($tokens as $at => $token) {
			if (!is_array($token) || $token[0] !== T_DOUBLE_COLON) {
				continue;
			}

			$class = $this->previous($tokens, $at);
			$name = $this->next($tokens, $at);
			$open = $name === null ? null : $this->next($tokens, $name);
			$first = $open === null ? null : $this->next($tokens, $open);

			if ($class === null || $first === null || $tokens[$open] !== '(') {
				continue;
			}

			$methods = self::STATICS[strtolower(ltrim(self::text($tokens[$class]), '\\'))] ?? [];
			$needsArgs = $methods[strtolower(self::text($tokens[$name]))] ?? null;

			if ($needsArgs === null || ($needsArgs && $tokens[$first] === ')')) {
				continue;
			}

			$tokens[$class][1] = '\\' . Calls::class;
			$moved = true;
		}

		return $moved;
	}

	/**
	 * Finds each call to a removed method, keyed by the index of its receiver's first token.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 *
	 * @return array<int, list<array<string, int|string>>>
	 *   Sites that start on each token index, with their start, last, open, close and method.
	 */
	private function sites(array $tokens): array
	{
		$sites = [];

		foreach ($tokens as $arrow => $token) {
			if (!is_array($token) || $token[0] !== T_OBJECT_OPERATOR) {
				continue;
			}

			$name = $this->next($tokens, $arrow);

			if (
				$name === null ||
				!is_array($tokens[$name]) ||
				$tokens[$name][0] !== T_STRING ||
				!isset(self::METHODS[strtolower($tokens[$name][1])])
			) {
				continue;
			}

			$open = $this->next($tokens, $name);

			if ($open === null || $tokens[$open] !== '(') {
				continue;
			}

			$close = $this->closing($tokens, $open);

			if ($close === null || $this->isFirstClass($tokens, $open, $close)) {
				continue;
			}

			$last = $this->previous($tokens, $arrow);

			if ($last === null) {
				continue;
			}

			$start = $this->receiverStart($tokens, $last);

			if ($start === null) {
				continue;
			}

			if (
				$start === $last &&
				in_array(strtolower(self::text($tokens[$last])), self::BARE, true)
			) {
				continue;
			}

			$before = $this->previous($tokens, $start);

			if (
				$before !== null &&
				is_array($tokens[$before]) &&
				in_array($tokens[$before][0], self::NOT_RECEIVER_AFTER, true)
			) {
				continue;
			}

			$sites[$start][] = [
				'start' => $start,
				'last' => $last,
				'open' => $open,
				'close' => $close,
				'method' => self::METHODS[strtolower($tokens[$name][1])],
			];
		}

		return $sites;
	}

	/**
	 * Writes the tokens from one index up to another, with each outermost call among them replaced.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param array<int, list<array<string, int|string>>> $sites
	 *   Sites by their first token.
	 * @param int $from
	 *   The first index to write.
	 * @param int $to
	 *   The index to stop before.
	 *
	 * @return string
	 *   The text.
	 */
	private function render(array $tokens, array $sites, int $from, int $to): string
	{
		$out = '';
		$at = $from;

		while ($at < $to) {
			$site = $this->outermost($sites, $at, $to);

			if ($site === null) {
				$out .= self::text($tokens[$at]);
				$at++;

				continue;
			}

			$newlines = '';

			for ($gap = $site['last'] + 1; $gap <= $site['open']; $gap++) {
				$newlines .= str_repeat("\n", substr_count(self::text($tokens[$gap]), "\n"));
			}

			$args = $this->render($tokens, $sites, $site['open'] + 1, $site['close']);

			if (preg_match('/^[ \t\r\n]*$/', $args) === 1) {
				$separator = '';
			} elseif (preg_match('/^[ \t\r\n]/', $args) === 1) {
				$separator = ',';
			} else {
				$separator = ', ';
			}

			$out .=
				'\\' .
				Calls::class .
				'::' .
				$site['method'] .
				'(' .
				$this->render($tokens, $sites, $site['start'], $site['last'] + 1) .
				$newlines .
				$separator .
				$args .
				')';
			$at = $site['close'] + 1;
		}

		return $out;
	}

	/**
	 * Picks the outermost site that starts on an index and ends before a bound.
	 *
	 * @param array<int, list<array<string, int|string>>> $sites
	 *   Sites by their first token.
	 * @param int $at
	 *   The index.
	 * @param int $to
	 *   The bound the site has to end before.
	 *
	 * @return array<string, int|string>|null
	 *   The site, or null when none starts there.
	 */
	private function outermost(array $sites, int $at, int $to): ?array
	{
		$best = null;

		foreach ($sites[$at] ?? [] as $site) {
			if ($site['close'] < $to && ($best === null || $site['close'] > $best['close'])) {
				$best = $site;
			}
		}

		return $best;
	}

	/**
	 * Finds the first token of the chain that ends at an index.
	 *
	 * A chain is variables, names, `->`, `?->` and `::` members, and the call and index groups
	 * that follow them. A parenthesised group that starts the chain, such as `(new Foo)`, is part
	 * of it too.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param int $at
	 *   The last token of the chain.
	 *
	 * @return int|null
	 *   The index of the first token, or null when the chain cannot be read.
	 */
	private function receiverStart(array $tokens, int $at): ?int
	{
		$start = $at;

		while (true) {
			if ($tokens[$at] === ')' || $tokens[$at] === ']') {
				$open = $this->opening($tokens, $at);

				if ($open === null) {
					return null;
				}

				$start = $open;
				$before = $this->previous($tokens, $open);

				if ($before === null) {
					return $start;
				}

				if (
					!$this->isName($tokens[$before]) &&
					$tokens[$before] !== ')' &&
					$tokens[$before] !== ']'
				) {
					return $start;
				}

				$at = $before;

				continue;
			}

			if (!$this->isName($tokens[$at])) {
				return null;
			}

			$start = $at;
			$before = $this->previous($tokens, $at);

			if ($before === null || !$this->isConnector($tokens[$before])) {
				return $start;
			}

			$at = $this->previous($tokens, $before);

			if ($at === null) {
				return null;
			}
		}
	}

	/**
	 * Finds the parenthesis that closes a group opened at an index.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the opening `(`.
	 *
	 * @return int|null
	 *   Index of the matching `)`, or null when the group never closes.
	 */
	private function closing(array $tokens, int $open): ?int
	{
		$depth = 0;

		for ($at = $open, $n = count($tokens); $at < $n; $at++) {
			if ($tokens[$at] === '(') {
				$depth++;
			} elseif ($tokens[$at] === ')' && --$depth === 0) {
				return $at;
			}
		}

		return null;
	}

	/**
	 * Finds the group a closing parenthesis or bracket belongs to.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param int $close
	 *   Index of the closing `)` or `]`.
	 *
	 * @return int|null
	 *   Index of the matching opening token, or null when none matches.
	 */
	private function opening(array $tokens, int $close): ?int
	{
		[$open, $shut] = $tokens[$close] === ')' ? ['(', ')'] : ['[', ']'];
		$depth = 0;

		for ($at = $close; $at >= 0; $at--) {
			if ($tokens[$at] === $shut) {
				$depth++;
			} elseif ($tokens[$at] === $open && --$depth === 0) {
				return $at;
			}
		}

		return null;
	}

	/**
	 * Checks for the first-class callable form, `->query(...)`, which has no argument list to move.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the opening `(`.
	 * @param int $close
	 *   Index of the closing `)`.
	 *
	 * @return bool
	 *   True when the parentheses hold only `...`.
	 */
	private function isFirstClass(array $tokens, int $open, int $close): bool
	{
		$first = $this->next($tokens, $open);

		return $first !== null &&
			is_array($tokens[$first]) &&
			$tokens[$first][0] === T_ELLIPSIS &&
			$this->next($tokens, $first) === $close;
	}

	/**
	 * Checks whether a token can be a name in a receiver chain.
	 *
	 * @param mixed $token
	 *   A token as `token_get_all()` gives it.
	 *
	 * @return bool
	 *   True for a variable, a name, or `static`.
	 */
	private function isName(mixed $token): bool
	{
		return is_array($token) && in_array($token[0], self::NAMES, true);
	}

	/**
	 * Checks whether a token joins two parts of a receiver chain.
	 *
	 * @param mixed $token
	 *   A token as `token_get_all()` gives it.
	 *
	 * @return bool
	 *   True for `->`, `?->` and `::`.
	 */
	private function isConnector(mixed $token): bool
	{
		return is_array($token) && in_array($token[0], self::CONNECTORS, true);
	}

	/**
	 * Finds the next token that is not whitespace or a comment.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param int $from
	 *   Index to start after.
	 *
	 * @return int|null
	 *   The index, or null at the end.
	 */
	private function next(array $tokens, int $from): ?int
	{
		for ($at = $from + 1, $n = count($tokens); $at < $n; $at++) {
			if (!$this->isSpace($tokens[$at])) {
				return $at;
			}
		}

		return null;
	}

	/**
	 * Finds the token before an index that is not whitespace or a comment.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param int $from
	 *   Index to start before.
	 *
	 * @return int|null
	 *   The index, or null at the start.
	 */
	private function previous(array $tokens, int $from): ?int
	{
		for ($at = $from - 1; $at >= 0; $at--) {
			if (!$this->isSpace($tokens[$at])) {
				return $at;
			}
		}

		return null;
	}

	/**
	 * Checks whether a token is whitespace or a comment.
	 *
	 * @param mixed $token
	 *   A token as `token_get_all()` gives it.
	 *
	 * @return bool
	 *   True for a token the scan steps over.
	 */
	private function isSpace(mixed $token): bool
	{
		return is_array($token) && in_array($token[0], self::SPACE, true);
	}

	/**
	 * Gives the text of a token.
	 *
	 * @param mixed $token
	 *   A token as `token_get_all()` gives it.
	 *
	 * @return string
	 *   The source text.
	 */
	private static function text(mixed $token): string
	{
		return is_array($token) ? $token[1] : $token;
	}
}

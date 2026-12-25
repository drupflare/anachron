<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Rewrites a Drupal 7 `Database::getConnection(target, key)->select(...)` to `db_select()`.
 *
 * `db_select()` is where the legacy entity tables are served, so a select on `node` written this
 * way reads the Drupal 11 node tables. The target and key become options of `db_select()`, and they
 * replace a same-named option of the original call, as the connection arguments did. A call with a
 * comment in it, or a named or spread argument, is left as written.
 */
final class LegacyDbSelectRewriter
{
	/**
	 * Rewrites every matching call in one source.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return string
	 *   The source with each matching call replaced by `db_select()`, or the same string when no
	 *   call matches.
	 */
	public function rewrite(string $code): string
	{
		$tokens = token_get_all($code);
		$replace = [];
		$claimed = [];
		foreach ($tokens as $index => $token) {
			if (isset($claimed[$index])) {
				continue;
			}
			$call = $this->match($tokens, $index);
			if ($call === null) {
				continue;
			}
			// ponytail: a call nested in an argument waits for a second run
			for ($k = $index; $k <= $call['close']; $k++) {
				$claimed[$k] = true;
			}
			$replace[$index] = $this->replacement($call['connect'], $call['select']);
			for ($k = $index + 1; $k <= $call['close']; $k++) {
				$replace[$k] = '';
			}
		}
		if ($replace === []) {
			return $code;
		}
		$out = '';
		foreach ($tokens as $index => $token) {
			$out .= $replace[$index] ?? $this->tokenText($token);
		}
		return $out;
	}

	/**
	 * Matches `Database::getConnection(...)->select(...)` starting at a token.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of the token that may start the call.
	 *
	 * @return array{connect: list<string>, select: list<string>, close: int}|null
	 *   The argument texts of both calls and the index of the select call's closing parenthesis, or
	 *   null when there is no match.
	 */
	private function match(array $tokens, int $index): ?array
	{
		if (!$this->isDatabaseClass($tokens[$index])) {
			return null;
		}
		$connect = $this->invocation($tokens, $index, '::', 'getconnection');
		if ($connect === null || count($connect['args']) > 2) {
			return null;
		}
		$select = $this->invocation($tokens, $connect['close'], '->', 'select');
		if ($select === null || count($select['args']) < 1 || count($select['args']) > 3) {
			return null;
		}
		for ($k = $index; $k <= $select['close']; $k++) {
			if (in_array($this->kind($tokens[$k]), [T_COMMENT, T_DOC_COMMENT], true)) {
				return null;
			}
		}
		return [
			'connect' => $connect['args'],
			'select' => $select['args'],
			'close' => $select['close'],
		];
	}

	/**
	 * Checks for `Database` or `\Database`, the Drupal 7 global class, and not a namespaced one.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 */
	private function isDatabaseClass(string|array $token): bool
	{
		if (!is_array($token)) {
			return false;
		}
		$lower = strtolower($token[1]);
		return ($token[0] === T_STRING && $lower === 'database') ||
			($token[0] === T_NAME_FULLY_QUALIFIED && $lower === '\\database');
	}

	/**
	 * Reads `<operator> name(args)` after a token and returns the argument texts and close index.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $from
	 *   Index of the token before the operator.
	 * @param string $operator
	 *   `::` or `->`.
	 * @param string $name
	 *   The method or function name, in lowercase.
	 *
	 * @return array{args: list<string>, close: int}|null
	 *   Null when the tokens do not read as that call, or an argument is not plain.
	 */
	private function invocation(array $tokens, int $from, string $operator, string $name): ?array
	{
		$at = $this->nextSignificant($tokens, $from);
		if ($at < 0 || $this->tokenText($tokens[$at]) !== $operator) {
			return null;
		}
		$word = $this->nextSignificant($tokens, $at);
		if (
			$word < 0 ||
			$this->kind($tokens[$word]) !== T_STRING ||
			strtolower($this->tokenText($tokens[$word])) !== $name
		) {
			return null;
		}
		$open = $this->nextSignificant($tokens, $word);
		if ($open < 0 || $this->tokenText($tokens[$open]) !== '(') {
			return null;
		}
		return $this->arguments($tokens, $open);
	}

	/**
	 * Splits the arguments of a call between its top-level commas.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the call's opening parenthesis.
	 *
	 * @return array{args: list<string>, close: int}|null
	 *   Null when the parentheses never balance or an argument is empty, named or spread.
	 */
	private function arguments(array $tokens, int $open): ?array
	{
		$segments = [];
		$start = $open + 1;
		$depth = 0;
		for ($k = $open + 1, $count = count($tokens); $k < $count; $k++) {
			$text = $this->tokenText($tokens[$k]);
			if ($depth === 0 && $text === ',') {
				$segments[] = [$start, $k - 1];
				$start = $k + 1;
			} elseif ($depth === 0 && $text === ')') {
				$segments[] = [$start, $k - 1];
				$args = $this->argumentTexts($tokens, $segments);
				return $args === null ? null : ['args' => $args, 'close' => $k];
			} elseif (in_array($text, ['(', '[', '{', '${'], true)) {
				$depth++;
			} elseif (in_array($text, [')', ']', '}'], true)) {
				$depth--;
			}
		}
		return null;
	}

	/**
	 * Returns the text of each argument, or none for an empty pair of parentheses.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param list<array{int, int}> $segments
	 *   The first and last index of each argument, with its whitespace.
	 *
	 * @return list<string>|null
	 *   Null when an argument is empty, named or spread.
	 */
	private function argumentTexts(array $tokens, array $segments): ?array
	{
		if (count($segments) === 1 && $this->core($tokens, $segments[0]) === null) {
			return [];
		}
		$texts = [];
		foreach ($segments as $segment) {
			$core = $this->core($tokens, $segment);
			if ($core === null || $this->isNamedOrSpread($tokens, $core)) {
				return null;
			}
			$texts[] = $this->text($tokens, $core[0], $core[1]);
		}
		return $texts;
	}

	/**
	 * Checks whether an argument starts with `...` or with `name:`.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{int, int} $core
	 *   The first and last non-whitespace index of the argument.
	 */
	private function isNamedOrSpread(array $tokens, array $core): bool
	{
		if ($this->tokenText($tokens[$core[0]]) === '...') {
			return true;
		}
		$second = $this->nextSignificant($tokens, $core[0]);
		return $second >= 0 && $second <= $core[1] && $this->tokenText($tokens[$second]) === ':';
	}

	/**
	 * Builds the `db_select()` call from the two argument lists.
	 *
	 * @param list<string> $connect
	 *   The arguments of `getConnection()`: target and key, each optional.
	 * @param list<string> $select
	 *   The arguments of `select()`: table, alias and options, the first required.
	 */
	private function replacement(array $connect, array $select): string
	{
		$alias = $select[1] ?? 'null';
		$options = $select[2] ?? null;
		if ($connect !== []) {
			$target = $connect[0] ?? "'default'";
			$key = $connect[1] ?? 'null';
			$pair = "'target' => $target, 'key' => $key";
			$options = $options === null ? "[$pair]" : "[...($options), $pair]";
		}
		$args = [$select[0]];
		if ($options !== null) {
			$args[] = $alias;
			$args[] = $options;
		} elseif (isset($select[1])) {
			$args[] = $alias;
		}
		return 'db_select(' . implode(', ', $args) . ')';
	}

	/**
	 * Returns the index of the next token that is not whitespace, or -1.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   The index to start after.
	 */
	private function nextSignificant(array $tokens, int $index): int
	{
		for ($k = $index + 1, $count = count($tokens); $k < $count; $k++) {
			if ($this->kind($tokens[$k]) !== T_WHITESPACE) {
				return $k;
			}
		}
		return -1;
	}

	/**
	 * Returns the first and last non-whitespace index of a range, or null when it has none.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{int, int} $range
	 *   The first and last index of the range.
	 *
	 * @return array{int, int}|null
	 */
	private function core(array $tokens, array $range): ?array
	{
		$first = null;
		$last = $range[0];
		for ($k = $range[0]; $k <= $range[1]; $k++) {
			if ($this->kind($tokens[$k]) === T_WHITESPACE) {
				continue;
			}
			$first ??= $k;
			$last = $k;
		}
		return $first === null ? null : [$first, $last];
	}

	/**
	 * Joins the text of the tokens from one index to another, inclusive.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 */
	private function text(array $tokens, int $from, int $to): string
	{
		$out = '';
		for ($k = $from; $k <= $to; $k++) {
			$out .= $this->tokenText($tokens[$k]);
		}
		return $out;
	}

	/**
	 * @param string|array{int, string, int} $token
	 */
	private function tokenText(string|array $token): string
	{
		return is_array($token) ? $token[1] : $token;
	}

	/**
	 * @param string|array{int, string, int} $token
	 */
	private function kind(string|array $token): string|int
	{
		return is_array($token) ? $token[0] : $token;
	}
}

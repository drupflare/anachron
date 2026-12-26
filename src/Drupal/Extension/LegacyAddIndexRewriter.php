<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Gives a Drupal 7 `->addIndex($table, $name, $fields)` call the `$spec` that Drupal 11 requires.
 *
 * The receiver is left as it is and only the missing argument is added: `db_index_spec(table,
 * fields)` becomes the fourth argument. A call with a named or spread argument, a comment, or a
 * function call in its table or fields is left as written, because those would run twice.
 *
 * A `->tablePrefix()` call, which Drupal 11's connection does not have, becomes `->getPrefix()`.
 */
final class LegacyAddIndexRewriter
{
	/**
	 * Rewrites every three-argument `->addIndex()` call in one source.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return string
	 *   The source with `db_index_spec()` added to each matching call, or the same string when no
	 *   call matches.
	 */
	public function rewrite(string $code): string
	{
		$tokens = token_get_all($code);
		$insert = [];
		$renamed = [];
		foreach ($tokens as $index => $token) {
			$call = $this->match($tokens, $index);
			if ($call !== null) {
				$insert[$call['close']] =
					', db_index_spec(' . $call['table'] . ', ' . $call['fields'] . ')';
			}
			if ($this->tokenText($token) === '->') {
				$name = $this->nextSignificant($tokens, $index);
				if ($name >= 0 && $this->tokenText($tokens[$name]) === 'tablePrefix') {
					$renamed[$name] = 'getPrefix';
				}
				if (
					$name >= 0 &&
					$this->tokenText($tokens[$name]) === 'key' &&
					$this->followsMerge($tokens, $index, $name)
				) {
					$renamed[$name] = 'keys';
				}
			}
		}
		if ($insert === [] && $renamed === []) {
			return $code;
		}
		$out = '';
		foreach ($tokens as $index => $token) {
			$out .= ($insert[$index] ?? '') . ($renamed[$index] ?? $this->tokenText($token));
		}
		return $out;
	}

	/**
	 * Tells a one-argument `->key()` chained straight on a `->merge()` call: Drupal 7 passed the
	 * whole key array there, which Drupal 11 takes as keys().
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $arrow
	 *   Index of the arrow before `key`.
	 * @param int $name
	 *   Index of `key`.
	 */
	private function followsMerge(array $tokens, int $arrow, int $name): bool
	{
		$open = $this->nextSignificant($tokens, $name);
		if ($open < 0 || $this->tokenText($tokens[$open]) !== '(') {
			return false;
		}
		$call = $this->arguments($tokens, $open);
		if ($call === null || count($call['args']) !== 1) {
			return false;
		}
		$depth = 0;
		$seen = false;
		for ($index = $arrow - 1; $index >= 0; $index--) {
			$text = $this->tokenText($tokens[$index]);
			if ($this->kind($tokens[$index]) === T_WHITESPACE) {
				continue;
			}
			if ($text === ')') {
				$depth++;
				$seen = true;
			} elseif ($text === '(') {
				$depth--;
				if ($depth === 0) {
					$before = $index - 1;
					while ($before >= 0 && $this->kind($tokens[$before]) === T_WHITESPACE) {
						$before--;
					}
					return strtolower($this->tokenText($tokens[$before])) === 'merge';
				}
			} elseif (!$seen) {
				return false;
			}
		}
		return false;
	}

	/**
	 * Matches `->addIndex(table, name, fields)` starting at an arrow token.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of the token that may be the arrow.
	 *
	 * @return array{table: string, fields: string, close: int}|null
	 *   The table and fields argument texts and the index of the call's closing parenthesis.
	 */
	private function match(array $tokens, int $index): ?array
	{
		if ($this->tokenText($tokens[$index]) !== '->') {
			return null;
		}
		$name = $this->nextSignificant($tokens, $index);
		if ($name < 0 || $this->kind($tokens[$name]) !== T_STRING) {
			return null;
		}
		if (strtolower($this->tokenText($tokens[$name])) !== 'addindex') {
			return null;
		}
		$open = $this->nextSignificant($tokens, $name);
		if ($open < 0 || $this->tokenText($tokens[$open]) !== '(') {
			return null;
		}
		$call = $this->arguments($tokens, $open);
		if ($call === null || count($call['args']) !== 3) {
			return null;
		}
		[$table, , $fields] = $call['args'];
		if (!$this->callFree($tokens, $table) || !$this->callFree($tokens, $fields)) {
			return null;
		}
		return [
			'table' => $this->text($tokens, $table[0], $table[1]),
			'fields' => $this->text($tokens, $fields[0], $fields[1]),
			'close' => $call['close'],
		];
	}

	/**
	 * Splits the arguments of a call between its top-level commas.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the call's opening parenthesis.
	 *
	 * @return array{args: list<array{int, int}>, close: int}|null
	 *   The first and last non-whitespace index of each argument, and the closing parenthesis. Null
	 *   when the call has a comment, an empty, named or spread argument, or never closes.
	 */
	private function arguments(array $tokens, int $open): ?array
	{
		$args = [];
		$start = $open + 1;
		$depth = 0;
		for ($k = $open + 1, $count = count($tokens); $k < $count; $k++) {
			$text = $this->tokenText($tokens[$k]);
			if (in_array($this->kind($tokens[$k]), [T_COMMENT, T_DOC_COMMENT], true)) {
				return null;
			}
			if ($depth === 0 && ($text === ',' || $text === ')')) {
				$core = $this->core($tokens, $start, $k - 1);
				if ($core === null || $this->isNamedOrSpread($tokens, $core)) {
					return null;
				}
				$args[] = $core;
				if ($text === ')') {
					return ['args' => $args, 'close' => $k];
				}
				$start = $k + 1;
			} elseif (in_array($text, ['(', '[', '{', '${'], true)) {
				$depth++;
			} elseif (in_array($text, [')', ']', '}'], true)) {
				$depth--;
			}
		}
		return null;
	}

	/**
	 * Checks that every opening parenthesis in an argument follows `array`, so no call runs twice.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{int, int} $range
	 *   The first and last index of the argument.
	 */
	private function callFree(array $tokens, array $range): bool
	{
		for ($k = $range[0]; $k <= $range[1]; $k++) {
			if ($this->tokenText($tokens[$k]) !== '(') {
				continue;
			}
			$before = $this->previousSignificant($tokens, $k);
			if ($before < 0 || strtolower($this->tokenText($tokens[$before])) !== 'array') {
				return false;
			}
		}
		return true;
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
	 * Returns the first and last non-whitespace index of a range, or null when it has none.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 */
	private function core(array $tokens, int $from, int $to): ?array
	{
		$first = null;
		$last = $from;
		for ($k = $from; $k <= $to; $k++) {
			if ($this->kind($tokens[$k]) === T_WHITESPACE) {
				continue;
			}
			$first ??= $k;
			$last = $k;
		}
		return $first === null ? null : [$first, $last];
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
	 * Returns the index of the previous token that is not whitespace, or -1.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   The index to start before.
	 */
	private function previousSignificant(array $tokens, int $index): int
	{
		for ($k = $index - 1; $k >= 0; $k--) {
			if ($this->kind($tokens[$k]) !== T_WHITESPACE) {
				return $k;
			}
		}
		return -1;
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

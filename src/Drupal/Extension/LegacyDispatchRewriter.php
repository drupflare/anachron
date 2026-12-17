<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Swaps the arguments of a Symfony 2 to 4 `->dispatch($name, $event)` call to the Symfony 7 order.
 */
final class LegacyDispatchRewriter
{
	/**
	 * Token kinds that can name the class in a class constant fetch.
	 */
	private const CLASS_NAMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC];

	/**
	 * Rewrites every matching dispatch call in one source.
	 *
	 * @param string $code
	 *   PHP source.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Left empty: a call that does not match is left as written, and nothing is refused.
	 *
	 * @return string
	 *   The source with each matching call's first two arguments swapped. Whitespace and newlines
	 *   stay where they were, or the same string when there is no match.
	 */
	public function rewrite(string $code, array &$refused = []): string
	{
		$tokens = token_get_all($code);
		$replace = [];
		$claimed = [];
		foreach ($tokens as $index => $token) {
			if (isset($claimed[$index]) || !$this->isMethodDispatch($tokens, $index)) {
				continue;
			}
			$call = $this->arguments($tokens, $this->nextNonSpace($tokens, $index));
			if ($call === null || count($call['segments']) !== 2) {
				continue;
			}
			$first = $this->core($tokens, ...$call['segments'][0]);
			$second = $this->core($tokens, ...$call['segments'][1]);
			if (
				$first === null ||
				$second === null ||
				!$this->isEventName($tokens, $first) ||
				$this->isNull($tokens, $second)
			) {
				continue;
			}
			// ponytail: a nested dispatch in the second argument waits for a second run
			for ($k = $index; $k <= $call['close']; $k++) {
				$claimed[$k] = true;
			}
			[$firstFrom, $firstTo] = $first;
			[$secondFrom, $secondTo] = $second;
			$replace[$firstFrom] = $this->text($tokens, $secondFrom, $secondTo);
			$replace[$secondFrom] = $this->text($tokens, $firstFrom, $firstTo);
			for ($k = $firstFrom + 1; $k <= $firstTo; $k++) {
				$replace[$k] = '';
			}
			for ($k = $secondFrom + 1; $k <= $secondTo; $k++) {
				$replace[$k] = '';
			}
		}
		if ($replace === []) {
			return $code;
		}
		$out = '';
		foreach ($tokens as $index => $token) {
			$out .= $replace[$index] ?? (is_array($token) ? $token[1] : $token);
		}
		return $out;
	}

	/**
	 * Checks whether the token at an index is `dispatch` called as a method.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of the token.
	 *
	 * @return bool
	 *   True for `dispatch(` after an object or nullsafe arrow, in any letter case.
	 */
	private function isMethodDispatch(array $tokens, int $index): bool
	{
		$token = $tokens[$index];
		if (!is_array($token) || $token[0] !== T_STRING || strtolower($token[1]) !== 'dispatch') {
			return false;
		}
		$prev = $this->previousNonSpace($tokens, $index);
		$open = $this->nextNonSpace($tokens, $index);
		return $prev >= 0 &&
			is_array($tokens[$prev]) &&
			in_array($tokens[$prev][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true) &&
			$open >= 0 &&
			$tokens[$open] === '(';
	}

	/**
	 * Splits the arguments of a call into the index ranges between its top-level commas.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the call's opening parenthesis.
	 *
	 * @return array{segments: array<int, array{int, int}>, close: int}|null
	 *   Each argument's first and last index, with its whitespace, and the index of the closing
	 *   parenthesis. Null when the parentheses never balance.
	 */
	private function arguments(array $tokens, int $open): ?array
	{
		$segments = [];
		$start = $open + 1;
		$depth = 0;
		for ($k = $open + 1, $count = count($tokens); $k < $count; $k++) {
			$token = $tokens[$k];
			if ($depth === 0 && $token === ',') {
				$segments[] = [$start, $k - 1];
				$start = $k + 1;
			} elseif ($depth === 0 && $token === ')') {
				$segments[] = [$start, $k - 1];
				return ['segments' => $segments, 'close' => $k];
			} elseif ($this->opens($token)) {
				$depth++;
			} elseif (in_array($token, [')', ']', '}'], true)) {
				$depth--;
			}
		}
		return null;
	}

	/**
	 * Checks whether a token opens a bracket level, including string interpolation.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 *
	 * @return bool
	 *   True for a parenthesis, bracket or brace, or an interpolation opener.
	 */
	private function opens(string|array $token): bool
	{
		return in_array($token, ['(', '[', '{'], true) ||
			(is_array($token) &&
				in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true));
	}

	/**
	 * Trims the whitespace from an argument's range.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $from
	 *   Index of the argument's first token.
	 * @param int $to
	 *   Index of the argument's last token.
	 *
	 * @return array{int, int}|null
	 *   The first and last non-whitespace index, or null for an empty argument.
	 */
	private function core(array $tokens, int $from, int $to): ?array
	{
		$first = null;
		$last = null;
		for ($k = $from; $k <= $to; $k++) {
			if (is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE) {
				continue;
			}
			$first ??= $k;
			$last = $k;
		}
		return $first === null ? null : [$first, $last];
	}

	/**
	 * Checks whether an argument is a string literal or a class constant fetch and nothing else.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{int, int} $range
	 *   The argument's first and last index.
	 *
	 * @return bool
	 *   True for one constant encapsed string, or `Name::CONSTANT`.
	 */
	private function isEventName(array $tokens, array $range): bool
	{
		$parts = $this->significant($tokens, $range);
		if (count($parts) === 1) {
			return is_array($tokens[$parts[0]]) &&
				$tokens[$parts[0]][0] === T_CONSTANT_ENCAPSED_STRING;
		}
		if (count($parts) !== 3) {
			return false;
		}
		[$name, $operator, $constant] = array_map(static fn(int $k) => $tokens[$k], $parts);
		return is_array($name) &&
			in_array($name[0], self::CLASS_NAMES, true) &&
			is_array($operator) &&
			$operator[0] === T_DOUBLE_COLON &&
			is_array($constant) &&
			$constant[0] === T_STRING;
	}

	/**
	 * Checks whether an argument is the literal `null`.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{int, int} $range
	 *   The argument's first and last index.
	 *
	 * @return bool
	 *   True for `null` in any letter case.
	 */
	private function isNull(array $tokens, array $range): bool
	{
		$parts = $this->significant($tokens, $range);
		return count($parts) === 1 &&
			is_array($tokens[$parts[0]]) &&
			$tokens[$parts[0]][0] === T_STRING &&
			strtolower($tokens[$parts[0]][1]) === 'null';
	}

	/**
	 * Lists the non-whitespace indexes in a range.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{int, int} $range
	 *   The first and last index.
	 *
	 * @return array<int, int>
	 *   The indexes whose token is not whitespace.
	 */
	private function significant(array $tokens, array $range): array
	{
		$parts = [];
		for ($k = $range[0]; $k <= $range[1]; $k++) {
			if (!is_array($tokens[$k]) || $tokens[$k][0] !== T_WHITESPACE) {
				$parts[] = $k;
			}
		}
		return $parts;
	}

	/**
	 * Returns the source text of a token range.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $from
	 *   Index of the first token.
	 * @param int $to
	 *   Index of the last token.
	 *
	 * @return string
	 *   The text as written.
	 */
	private function text(array $tokens, int $from, int $to): string
	{
		$out = '';
		for ($k = $from; $k <= $to; $k++) {
			$out .= is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
		}
		return $out;
	}

	/**
	 * Finds the nearest token before an index that is not whitespace.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index to search before.
	 *
	 * @return int
	 *   The index found, or -1 when only whitespace precedes it.
	 */
	private function previousNonSpace(array $tokens, int $index): int
	{
		for ($k = $index - 1; $k >= 0; $k--) {
			if (!is_array($tokens[$k]) || $tokens[$k][0] !== T_WHITESPACE) {
				return $k;
			}
		}
		return -1;
	}

	/**
	 * Finds the next token after an index that is not whitespace.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   The index to start after.
	 *
	 * @return int
	 *   The index found, or -1 at the end of the list.
	 */
	private function nextNonSpace(array $tokens, int $index): int
	{
		for ($k = $index + 1; $k < count($tokens); $k++) {
			if (!is_array($tokens[$k]) || $tokens[$k][0] !== T_WHITESPACE) {
				return $k;
			}
		}
		return -1;
	}
}

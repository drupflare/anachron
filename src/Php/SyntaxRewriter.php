<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Php;

/**
 * Rewrites the curly string offset syntax PHP 8.0 removed ($str{0}) to square brackets.
 *
 * Each replacement stays on its own line, so the output keeps the input's line count and every
 * line number in a stack trace.
 */
final class SyntaxRewriter
{
	/**
	 * Constructs a rewriter.
	 *
	 * @param string|null $requestTime
	 *   An expression that answers the current request time. When set, every use of the
	 *   REQUEST_TIME constant becomes that expression, because a constant freezes at the first
	 *   request in a process that serves many. Null leaves the constant alone.
	 * @param array<int, string> $untypedParameters
	 *   Parameter names, without the dollar sign, whose `array` type is dropped. Code written
	 *   for an array that a host now passes as an object, one that reads like an array, fails
	 *   on the type alone.
	 */
	public function __construct(
		private readonly ?string $requestTime = null,
		private readonly array $untypedParameters = [],
	) {}

	/**
	 * Rewrites every curly offset, and the request time constant when configured, in a source.
	 *
	 * @param string $code
	 *   PHP source.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives each use of the constant that cannot become an expression, because PHP
	 *   evaluates its position at compile time. Those uses stay as written.
	 *
	 * @return string
	 *   The rewritten source, or the same string when there is nothing to rewrite.
	 */
	public function rewrite(string $code, array &$refused = []): string
	{
		$tokens = token_get_all($code);
		$replace = $this->requestTimeSites($tokens, $refused) + $this->untypedSites($tokens);
		foreach ($tokens as $index => $token) {
			if ($token !== '{' || $index === 0 || !$this->startsOffset($tokens, $index, $replace)) {
				continue;
			}
			$close = $this->closingBrace($tokens, $index);
			if ($close === null || !$this->isExpression($tokens, $index + 1, $close)) {
				continue;
			}
			$replace[$index] = '[';
			$replace[$close] = ']';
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
	 * Checks whether the brace at an index follows something that can take an offset.
	 *
	 * Whitespace between the two is allowed, as PHP 7 allowed `$s {0}`.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the brace.
	 * @param array<int, string> $replace
	 *   Replacements decided so far, which make a closing brace count as a bracket.
	 *
	 * @return bool
	 *   True when the brace is an offset opener.
	 */
	private function startsOffset(array $tokens, int $open, array $replace): bool
	{
		$prev = $this->previousNonSpace($tokens, $open);
		if ($prev < 0) {
			return false;
		}
		if ($tokens[$prev] === '}') {
			return ($replace[$prev] ?? null) === ']';
		}
		return $this->isOffsetHead($tokens, $prev);
	}

	/**
	 * Checks whether a token can take a curly offset.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of the token.
	 *
	 * @return bool
	 *   True for a variable, a bracket, or a property name after an arrow.
	 */
	private function isOffsetHead(array $tokens, int $index): bool
	{
		$token = $tokens[$index];
		if (is_array($token)) {
			return $token[0] === T_VARIABLE ||
				($token[0] === T_STRING && $this->followsArrow($tokens, $index));
		}
		return $token === ']';
	}

	/**
	 * Checks whether the token at an index follows an object or nullsafe arrow.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of the token.
	 *
	 * @return bool
	 *   True when the nearest non-space token before it is an arrow.
	 */
	private function followsArrow(array $tokens, int $index): bool
	{
		$prev = $this->previousNonSpace($tokens, $index);
		return $prev >= 0 &&
			is_array($tokens[$prev]) &&
			in_array($tokens[$prev][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true);
	}

	/**
	 * Finds the brace that closes the one at an index.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the opening brace.
	 *
	 * @return int|null
	 *   Index of the matching closing brace, or null when the braces never balance.
	 */
	private function closingBrace(array $tokens, int $open): ?int
	{
		$depth = 0;
		for ($k = $open, $count = count($tokens); $k < $count; $k++) {
			if ($this->opens($tokens[$k])) {
				$depth++;
			} elseif ($tokens[$k] === '}') {
				$depth--;
				if ($depth === 0) {
					return $k;
				}
			}
		}
		return null;
	}

	/**
	 * Checks whether a token opens a brace level, including string interpolation.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 *
	 * @return bool
	 *   True for a plain brace, a string brace, or a dollar brace.
	 */
	private function opens(string|array $token): bool
	{
		return $token === '{' ||
			(is_array($token) &&
				in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true));
	}

	/**
	 * Checks whether the tokens between two braces form an offset expression.
	 *
	 * A block brace inside the range (a property hook body, for one) fails the check: a
	 * semicolon at the top level, or a brace after anything other than a variable, a bracket,
	 * a closing brace or a property name.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $start
	 *   Index of the first token after the opening brace.
	 * @param int $end
	 *   Index of the closing brace.
	 *
	 * @return bool
	 *   True when the range holds at least one non-space token and reads as an expression.
	 */
	private function isExpression(array $tokens, int $start, int $end): bool
	{
		$depth = 0;
		for ($k = $start; $k < $end; $k++) {
			$token = $tokens[$k];
			if ($depth === 0 && $token === ';') {
				return false;
			}
			if ($depth === 0 && $token === '{') {
				$prev = $this->previousNonSpace($tokens, $k);
				if ($prev < 0 || ($tokens[$prev] !== '}' && !$this->isOffsetHead($tokens, $prev))) {
					return false;
				}
			}
			if ($this->opens($tokens[$k])) {
				$depth++;
			} elseif ($token === '}') {
				$depth--;
			}
		}
		return $this->previousNonSpace($tokens, $end) >= $start;
	}

	/**
	 * Finds the uses of the request time constant and the expression each becomes.
	 *
	 * A use in a parameter default, a constant declaration, or a class body outside a method is
	 * refused: PHP evaluates those at compile time and a call there is a fatal error.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives the refused uses.
	 *
	 * @return array<int, string>
	 *   The expression to write at each token index.
	 */
	private function requestTimeSites(array $tokens, array &$refused): array
	{
		if ($this->requestTime === null) {
			return [];
		}
		$replace = [];
		$braces = [];
		$parens = [];
		$pending = null;
		$const = false;
		foreach ($tokens as $index => $token) {
			if (!is_array($token)) {
				if ($token === '(') {
					$parens[] = $this->opensParameters($tokens, $index);
				} elseif ($token === ')') {
					array_pop($parens);
				} elseif ($token === '{') {
					$braces[] = $pending ?? 'other';
					$pending = null;
				} elseif ($token === '}') {
					array_pop($braces);
				} elseif ($token === ';') {
					$pending = null;
					$const = false;
				}
				continue;
			}
			if (in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
				$braces[] = 'other';
			} elseif (in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
				$prev = $this->previousNonSpace($tokens, $index);
				if (
					$prev < 0 ||
					!is_array($tokens[$prev]) ||
					$tokens[$prev][0] !== T_DOUBLE_COLON
				) {
					$pending = 'class';
				}
			} elseif ($token[0] === T_FUNCTION) {
				$pending = 'function';
			} elseif ($token[0] === T_CONST) {
				$const = true;
			} elseif ($this->isRequestTime($tokens, $index)) {
				$reason = match (true) {
					$const => 'a constant declaration',
					in_array(true, $parens, true) => 'a parameter default',
					end($braces) === 'class' => 'a class body outside a method',
					default => null,
				};
				if ($reason === null) {
					$replace[$index] = $this->requestTime;
				} else {
					$refused[] = ['line' => $token[2], 'reason' => $reason];
				}
			}
		}
		return $replace;
	}

	/**
	 * Finds the type tokens to drop from the parameters named in the constructor.
	 *
	 * Only a type that holds `array` goes (`array`, `?array`, `array|null`); any other type on the
	 * parameter stays. Whitespace is kept, so each line keeps its number.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 *
	 * @return array<int, string>
	 *   An empty string at each type token index.
	 */
	private function untypedSites(array $tokens): array
	{
		if ($this->untypedParameters === []) {
			return [];
		}
		$names = array_map(
			static fn(string $name): string => '$' . $name,
			$this->untypedParameters,
		);
		$replace = [];
		$parens = [];
		foreach ($tokens as $index => $token) {
			if ($token === '(') {
				$parens[] = $this->opensParameters($tokens, $index);
			} elseif ($token === ')') {
				array_pop($parens);
			} elseif (
				is_array($token) &&
				$token[0] === T_VARIABLE &&
				in_array($token[1], $names, true) &&
				end($parens) === true
			) {
				$type = $this->typeBefore($tokens, $index);
				$holdsArray = array_filter(
					$type,
					static fn(int $i): bool => is_array($tokens[$i]) && $tokens[$i][0] === T_ARRAY,
				);
				if ($holdsArray !== []) {
					foreach ($type as $i) {
						$replace[$i] = '';
					}
				}
			}
		}
		return $replace;
	}

	/**
	 * Finds the type tokens of the parameter whose variable sits at an index.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $variable
	 *   Index of the variable.
	 *
	 * @return array<int, int>
	 *   Indexes of the type tokens between the previous comma or parenthesis and the variable,
	 *   leaving out whitespace, a reference marker and a spread. Empty when something that is not
	 *   a type, such as a visibility keyword, sits there.
	 */
	private function typeBefore(array $tokens, int $variable): array
	{
		$type = [];
		for ($k = $variable - 1; $k >= 0; $k--) {
			$token = $tokens[$k];
			if (is_array($token) && $token[0] === T_WHITESPACE) {
				continue;
			}
			if ($this->isReferenceOrSpread($token)) {
				continue;
			}
			if ($token === '(' || $token === ',') {
				break;
			}
			$parts = [T_ARRAY, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
			if (
				$token !== '?' &&
				$token !== '|' &&
				!(is_array($token) && in_array($token[0], $parts, true))
			) {
				return [];
			}
			$type[] = $k;
		}
		return $type;
	}

	/**
	 * Checks whether the parenthesis at an index opens a parameter list.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the parenthesis.
	 *
	 * @return bool
	 *   True after `function`, `fn`, or `function name`, with an optional reference marker.
	 */
	private function opensParameters(array $tokens, int $open): bool
	{
		$prev = $this->previousNonSpace($tokens, $open);
		if ($prev < 0 || !is_array($tokens[$prev])) {
			return false;
		}
		if (in_array($tokens[$prev][0], [T_FUNCTION, T_FN], true)) {
			return true;
		}
		$before = $this->previousNonSpace($tokens, $prev);
		if ($before >= 0 && $this->isReferenceOrSpread($tokens[$before])) {
			$before = $this->previousNonSpace($tokens, $before);
		}
		return $before >= 0 && is_array($tokens[$before]) && $tokens[$before][0] === T_FUNCTION;
	}

	/**
	 * Checks whether a token is a reference marker or a spread.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 *
	 * @return bool
	 *   True for an ampersand in either form PHP 8.1 lexes, or an ellipsis.
	 */
	private function isReferenceOrSpread(string|array $token): bool
	{
		return $token === '&' ||
			(is_array($token) &&
				in_array(
					$token[0],
					[
						T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG,
						T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG,
						T_ELLIPSIS,
					],
					true,
				));
	}

	/**
	 * Checks whether the token at an index is a use of the request time constant.
	 *
	 * A property, a class constant, a function call, a declaration and a named argument share
	 * the name and are not uses.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of the token.
	 *
	 * @return bool
	 *   True for the bare or fully qualified name used as a value.
	 */
	private function isRequestTime(array $tokens, int $index): bool
	{
		$token = $tokens[$index];
		$names = [T_STRING => 'REQUEST_TIME', T_NAME_FULLY_QUALIFIED => '\REQUEST_TIME'];
		if (($names[$token[0]] ?? null) !== $token[1]) {
			return false;
		}
		$prev = $this->previousNonSpace($tokens, $index);
		if (
			$prev >= 0 &&
			is_array($tokens[$prev]) &&
			in_array(
				$tokens[$prev][0],
				[
					T_OBJECT_OPERATOR,
					T_NULLSAFE_OBJECT_OPERATOR,
					T_DOUBLE_COLON,
					T_FUNCTION,
					T_CONST,
					T_NAMESPACE,
					T_USE,
				],
				true,
			)
		) {
			return false;
		}
		$next = $index + 1;
		while (
			isset($tokens[$next]) &&
			is_array($tokens[$next]) &&
			$tokens[$next][0] === T_WHITESPACE
		) {
			$next++;
		}
		$after = $tokens[$next] ?? null;
		if ($after === '(') {
			return false;
		}
		return !($after === ':' && $prev >= 0 && in_array($tokens[$prev], ['(', ','], true));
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
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Php;

use Closure;

/**
 * The bodies of `create_function()` calls that are only known at run time, run without `eval`.
 *
 * Two shapes are read: the plural rule a gettext reader builds from a translation's header, and a
 * string literal put in front of the one argument. The rule's expression is parsed here as C reads
 * it, over `$n`, numbers, operators and parentheses. Nothing else runs.
 */
final class RuntimeFunction
{
	/**
	 * Longest rule read; a real header's expression is well under this.
	 */
	private const LIMIT = 1000;

	/**
	 * Binary operators from the loosest binding to the tightest.
	 */
	private const LEVELS = [
		['||'],
		['&&'],
		['==', '!='],
		['<', '>', '<=', '>='],
		['+', '-'],
		['*', '/', '%'],
	];

	/**
	 * Builds the closure for one call.
	 *
	 * @param string $args
	 *   The parameter list, as passed to create_function().
	 * @param string $code
	 *   The function body.
	 *
	 * @return Closure|null
	 *   The closure, or null when the body is not one of the two shapes.
	 */
	public static function create(string $args, string $code): ?Closure
	{
		return self::plural($args, $code) ?? self::prefix($args, $code);
	}

	/**
	 * Reads `$index = (int)(RULE); return ($index < N)? $index : N - 1;`.
	 */
	private static function plural(string $args, string $code): ?Closure
	{
		$shape =
			'/^\s*\$index\s*=\s*\(int\)\s*\((.+)\);\s*' .
			'return\s*\(\$index\s*<\s*(\d+)\)\s*\?\s*\$index\s*:\s*\2\s*-\s*1;\s*$/s';

		if (
			$args !== '$n' ||
			preg_match($shape, $code, $found) !== 1 ||
			strlen($found[1]) > self::LIMIT
		) {
			return null;
		}

		$pattern = '/\d+|\$n|\|\||&&|==|!=|<=|>=|[-+*\/%<>!?:()]/';
		preg_match_all($pattern, $found[1], $matches);
		$tokens = $matches[0];

		if (implode('', $tokens) !== preg_replace('/\s+/', '', $found[1])) {
			return null;
		}

		$at = 0;
		$rule = self::ternary($tokens, $at);

		if ($rule === null || $at !== count($tokens)) {
			return null;
		}

		$forms = (int) $found[2];

		return static function (mixed $n) use ($rule, $forms): int {
			$index = (int) $rule($n);

			return $index < $forms ? $index : $forms - 1;
		};
	}

	/**
	 * Reads `return 'literal'.$x;`, the literal as var_export() writes it.
	 */
	private static function prefix(string $args, string $code): ?Closure
	{
		if (preg_match('/^\s*\$\w+\s*$/', $args) !== 1) {
			return null;
		}

		$variable = preg_quote(trim($args), '/');
		$shape = "/^\\s*return\\s+'((?:[^'\\\\]|\\\\.)*)'\\s*\\.\\s*$variable\\s*;\\s*$/s";

		if (preg_match($shape, $code, $found) !== 1) {
			return null;
		}

		$prefix = preg_replace('/\\\\([\\\\\'])/', '$1', $found[1]);

		return static fn(mixed $value): string => $prefix . $value;
	}

	/**
	 * Parses a conditional, which groups to the right as in C.
	 *
	 * @param array<int, string> $tokens
	 *   The expression's tokens.
	 * @param int $at
	 *   The next token to read, moved past what is read.
	 */
	private static function ternary(array $tokens, int &$at): ?Closure
	{
		$test = self::binary($tokens, $at, 0);

		if ($test === null || ($tokens[$at] ?? '') !== '?') {
			return $test;
		}

		$at++;
		$yes = self::ternary($tokens, $at);

		if ($yes === null || ($tokens[$at] ?? '') !== ':') {
			return null;
		}

		$at++;
		$no = self::ternary($tokens, $at);

		return $no === null ? null : static fn(mixed $n): mixed => $test($n) ? $yes($n) : $no($n);
	}

	/**
	 * Parses the binary operators of one level and every tighter one.
	 *
	 * @param array<int, string> $tokens
	 *   The expression's tokens.
	 * @param int $at
	 *   The next token to read, moved past what is read.
	 * @param int $level
	 *   Index into LEVELS of the loosest operators to read.
	 */
	private static function binary(array $tokens, int &$at, int $level): ?Closure
	{
		if ($level === count(self::LEVELS)) {
			return self::unary($tokens, $at);
		}

		$left = self::binary($tokens, $at, $level + 1);

		while ($left !== null && in_array($tokens[$at] ?? '', self::LEVELS[$level], true)) {
			$operator = $tokens[$at++];
			$right = self::binary($tokens, $at, $level + 1);
			$left = $right === null ? null : self::apply($operator, $left, $right);
		}

		return $left;
	}

	/**
	 * Parses a negation, a number, `$n` or a parenthesised expression.
	 *
	 * @param array<int, string> $tokens
	 *   The expression's tokens.
	 * @param int $at
	 *   The next token to read, moved past what is read.
	 */
	private static function unary(array $tokens, int &$at): ?Closure
	{
		$token = $tokens[$at++] ?? '';

		if ($token === '!' || $token === '-') {
			$value = self::unary($tokens, $at);

			if ($value === null) {
				return null;
			}

			return $token === '!'
				? static fn(mixed $n): int => (int) !$value($n)
				: static fn(mixed $n): mixed => -$value($n);
		}

		if ($token === '(') {
			$inner = self::ternary($tokens, $at);

			return $inner !== null && ($tokens[$at++] ?? '') === ')' ? $inner : null;
		}

		if ($token === '$n') {
			return static fn(mixed $n): mixed => $n;
		}

		return ctype_digit($token) ? static fn(mixed $n): int => (int) $token : null;
	}

	/**
	 * Joins two parsed operands.
	 */
	private static function apply(string $operator, Closure $a, Closure $b): Closure
	{
		return match ($operator) {
			'||' => static fn(mixed $n): int => (int) ($a($n) || $b($n)),
			'&&' => static fn(mixed $n): int => (int) ($a($n) && $b($n)),
			'==' => static fn(mixed $n): int => (int) ($a($n) == $b($n)),
			'!=' => static fn(mixed $n): int => (int) ($a($n) != $b($n)),
			'<' => static fn(mixed $n): int => (int) ($a($n) < $b($n)),
			'>' => static fn(mixed $n): int => (int) ($a($n) > $b($n)),
			'<=' => static fn(mixed $n): int => (int) ($a($n) <= $b($n)),
			'>=' => static fn(mixed $n): int => (int) ($a($n) >= $b($n)),
			'+' => static fn(mixed $n): mixed => $a($n) + $b($n),
			'-' => static fn(mixed $n): mixed => $a($n) - $b($n),
			'*' => static fn(mixed $n): mixed => $a($n) * $b($n),
			'/' => static fn(mixed $n): mixed => $a($n) / $b($n),
			// the last operator LEVELS lists is %
			default => static fn(mixed $n): int => (int) $a($n) % (int) $b($n),
		};
	}
}

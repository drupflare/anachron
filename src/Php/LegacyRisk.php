<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Php;

/**
 * Counts the code patterns in legacy PHP that anachron does not make safe.
 *
 * Running old code on a current core leaves the module's own logic as it was, so a query built
 * by concatenation is still one. The scan is a token pass and counts patterns that need a
 * reviewer; a count is not a finding. Names of functions that take a query string come from the
 * caller, so this file names no CMS.
 */
final class LegacyRisk
{
	private const SHELL = ['exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open'];
	private const INPUT = ['$_GET', '$_POST', '$_REQUEST', '$_COOKIE'];
	private const ESCAPERS = [
		'htmlspecialchars',
		'htmlentities',
		'check_plain',
		'filter_xss',
		'filter_xss_admin',
		'intval',
		'urlencode',
	];

	/**
	 * Creates the object.
	 *
	 * @param list<string> $queryFunctions
	 *   Functions whose first argument is a query string.
	 */
	public function __construct(private readonly array $queryFunctions = []) {}

	/**
	 * Lists every risky pattern with its line.
	 *
	 * @return list<array{pattern: string, line: int}>
	 *   One entry per match.
	 */
	public function scan(string $code): array
	{
		$tokens = token_get_all($code);
		$hits = [];
		foreach ($tokens as $i => $token) {
			if (!is_array($token)) {
				continue;
			}
			$line = $token[2];
			$name = $token[1];
			if ($token[0] === T_EVAL) {
				$hits[] = ['pattern' => 'eval', 'line' => $line];
			} elseif ($token[0] === T_VARIABLE && in_array($name, self::INPUT, true)) {
				$hits[] = ['pattern' => 'request input read directly', 'line' => $line];
			} elseif ($token[0] === T_STRING && $this->isCall($tokens, $i)) {
				$pattern = $this->callPattern($tokens, $i, strtolower($name));
				if ($pattern !== null) {
					$hits[] = ['pattern' => $pattern, 'line' => $line];
				}
			} elseif ($token[0] === T_ECHO || $token[0] === T_PRINT) {
				if ($this->echoesInput($tokens, $i)) {
					$hits[] = ['pattern' => 'request input echoed unescaped', 'line' => $line];
				}
			}
		}
		return $hits;
	}

	/**
	 * Counts every risky pattern.
	 *
	 * @return array<string, int>
	 *   Counts keyed by pattern.
	 */
	public function count(string $code): array
	{
		$counts = [];
		foreach ($this->scan($code) as $hit) {
			$counts[$hit['pattern']] = ($counts[$hit['pattern']] ?? 0) + 1;
		}
		ksort($counts);
		return $counts;
	}

	/**
	 * Tells whether the token at an index is a function call.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $i
	 *   Index of the token.
	 */
	private function isCall(array $tokens, int $i): bool
	{
		$next = $this->next($tokens, $i);
		$prev = $this->previous($tokens, $i);
		return $next !== null &&
			$tokens[$next] === '(' &&
			!(
				$prev !== null &&
				is_array($tokens[$prev]) &&
				in_array(
					$tokens[$prev][0],
					[T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION],
					true,
				)
			);
	}

	/**
	 * Names the risky pattern a call matches.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $i
	 *   Index of the token.
	 * @param string $name
	 *   The lowercased function name.
	 */
	private function callPattern(array $tokens, int $i, string $name): ?string
	{
		if (in_array($name, self::SHELL, true)) {
			return 'shell command';
		}
		if ($name === 'unserialize') {
			return 'unserialize';
		}
		if ($name === 'extract') {
			return 'extract';
		}
		if (
			in_array($name, $this->queryFunctions, true) &&
			$this->firstArgumentIsBuilt($tokens, $i)
		) {
			return 'query string built by concatenation or interpolation';
		}
		return null;
	}

	/**
	 * Tells whether the first argument is built by concatenation or interpolation.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $i
	 *   Index of the token.
	 */
	private function firstArgumentIsBuilt(array $tokens, int $i): bool
	{
		$open = $this->next($tokens, $i);
		$depth = 0;
		$quoted = false;
		for ($k = (int) $open, $n = count($tokens); $k < $n; $k++) {
			$t = $tokens[$k];
			if ($t === '(' || $t === '[') {
				$depth++;
			} elseif ($t === ')' || $t === ']') {
				$depth--;
				if ($depth === 0) {
					return false;
				}
			} elseif ($t === '"') {
				$quoted = !$quoted;
			} elseif ($depth === 1 && $t === ',') {
				return false;
			} elseif ($t === '.' && $depth === 1 && !$quoted) {
				return true;
			} elseif (is_array($t) && $quoted && $t[0] === T_VARIABLE) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Tells whether an echo statement prints request input unescaped.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $i
	 *   Index of the token.
	 */
	private function echoesInput(array $tokens, int $i): bool
	{
		$input = false;
		for ($k = $i + 1, $n = count($tokens); $k < $n && $tokens[$k] !== ';'; $k++) {
			$t = $tokens[$k];
			if (is_array($t) && $t[0] === T_VARIABLE && in_array($t[1], self::INPUT, true)) {
				$input = true;
			} elseif (
				is_array($t) &&
				$t[0] === T_STRING &&
				in_array(strtolower($t[1]), self::ESCAPERS, true)
			) {
				return false;
			}
		}
		return $input;
	}

	/**
	 * Finds the next token that is not whitespace.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $i
	 *   Index of the token.
	 */
	private function next(array $tokens, int $i): ?int
	{
		for ($k = $i + 1, $n = count($tokens); $k < $n; $k++) {
			if (!is_array($tokens[$k]) || $tokens[$k][0] !== T_WHITESPACE) {
				return $k;
			}
		}
		return null;
	}

	/**
	 * Finds the previous token that is not whitespace.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $i
	 *   Index of the token.
	 */
	private function previous(array $tokens, int $i): ?int
	{
		for ($k = $i - 1; $k >= 0; $k--) {
			if (!is_array($tokens[$k]) || $tokens[$k][0] !== T_WHITESPACE) {
				return $k;
			}
		}
		return null;
	}
}

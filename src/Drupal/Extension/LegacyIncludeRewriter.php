<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Replaces a require of a Drupal 7 core include with `true`: its functions are already defined.
 */
final class LegacyIncludeRewriter
{
	private const KEYWORDS = [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE];

	/**
	 * Names of the Drupal 7 core includes whose functions anachron defines.
	 */
	private const INCLUDES = [
		'actions',
		'ajax',
		'bootstrap',
		'common',
		'database',
		'errors',
		'file',
		'file.mimetypes',
		'form',
		'image',
		'install',
		'install.core',
		'iso',
		'language',
		'locale',
		'mail',
		'menu',
		'module',
		'pager',
		'password',
		'path',
		'session',
		'tablesort',
		'theme',
		'token',
		'unicode',
		'utility',
	];

	/**
	 * Rewrites every matching require or include in one source.
	 *
	 * @param string $code
	 *   PHP source.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Left empty: every match is replaced, so nothing is refused.
	 *
	 * @return string
	 *   The source with each match replaced by `true` and its newlines kept, or the same string
	 *   when there is no match.
	 */
	public function rewrite(string $code, array &$refused = []): string
	{
		$tokens = token_get_all($code);
		$replace = [];
		foreach ($tokens as $index => $token) {
			if (!is_array($token) || !in_array($token[0], self::KEYWORDS, true)) {
				continue;
			}
			$end = $this->matchEnd($tokens, $index);
			if ($end === null) {
				continue;
			}
			$newlines = 0;
			for ($k = $index; $k <= $end; $k++) {
				$text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
				$newlines += substr_count($text, "\n");
			}
			$replace[$index] = 'true' . str_repeat("\n", $newlines);
			for ($k = $index + 1; $k <= $end; $k++) {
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
	 * Finds the last token of a `DRUPAL_ROOT . '/includes/NAME.inc'` expression after a keyword.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $keyword
	 *   Index of the require or include keyword.
	 *
	 * @return int|null
	 *   Index of the final token, the closing parenthesis when the expression has one, or null
	 *   when the tokens after the keyword are not a matching include.
	 */
	private function matchEnd(array $tokens, int $keyword): ?int
	{
		$cursor = $this->next($tokens, $keyword);
		$wrapped = $cursor !== null && $tokens[$cursor] === '(';
		if ($wrapped) {
			$cursor = $this->next($tokens, $cursor);
		}
		if (
			$cursor === null ||
			!is_array($tokens[$cursor]) ||
			$tokens[$cursor][1] !== 'DRUPAL_ROOT'
		) {
			return null;
		}
		$cursor = $this->next($tokens, $cursor);
		if ($cursor === null || $tokens[$cursor] !== '.') {
			return null;
		}
		$cursor = $this->next($tokens, $cursor);
		if ($cursor === null || !$this->isIncludeLiteral($tokens[$cursor])) {
			return null;
		}
		if (!$wrapped) {
			return $cursor;
		}
		$cursor = $this->next($tokens, $cursor);
		return $cursor !== null && $tokens[$cursor] === ')' ? $cursor : null;
	}

	/**
	 * Checks whether a token is a string literal naming a Drupal 7 core include.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 *
	 * @return bool
	 *   True for `/includes/NAME.inc` with no escapes or variables, where NAME is in the list.
	 */
	private function isIncludeLiteral(string|array $token): bool
	{
		if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
			return false;
		}
		if (preg_match('/^(["\'])\/includes\/([a-z.]+)\.inc\1$/', $token[1], $match) !== 1) {
			return false;
		}
		return in_array($match[2], self::INCLUDES, true);
	}

	/**
	 * Finds the next token that is not whitespace.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   The index to start after.
	 *
	 * @return int|null
	 *   The index found, or null at the end of the list.
	 */
	private function next(array $tokens, int $index): ?int
	{
		for ($k = $index + 1; $k < count($tokens); $k++) {
			if (!is_array($tokens[$k]) || $tokens[$k][0] !== T_WHITESPACE) {
				return $k;
			}
		}
		return null;
	}
}

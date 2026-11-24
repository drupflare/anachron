<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Wraps every procedural `hook_hook_info` implementation so its answer has the shape Drupal 11 reads.
 *
 * Drupal 7 read each entry's group with `isset()`, so an implementation could answer
 * `'apps_server' => ''` and nothing complained. Drupal 11 compiles the container by calling the
 * function and indexing `$info['group']` on each entry, which is a fatal on a string. The function
 * keeps its name and its body; it is renamed with a suffix and a wrapper under the old name passes
 * the answer through `LegacyHookInfo::normalise()`.
 */
final class HookInfoRewriter
{
	/**
	 * Suffix of the renamed original.
	 */
	public const SUFFIX = '_unnormalised';

	/**
	 * Rewrites one PHP source string.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return string
	 *   The source with each top level `NAME_hook_info` renamed and wrapped, or the same string when
	 *   it has none.
	 */
	public function rewrite(string $code): string
	{
		if (!str_contains($code, '_hook_info')) {
			return $code;
		}
		$tokens = token_get_all($code);
		$depth = 0;
		$rename = [];
		foreach ($tokens as $index => $token) {
			if (
				$token === '{' ||
				(is_array($token) &&
					in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
			) {
				$depth++;
			} elseif ($token === '}') {
				$depth--;
			} elseif (is_array($token) && $token[0] === T_FUNCTION && $depth === 0) {
				$name = $this->nameAfter($tokens, $index);
				if (
					$name !== null &&
					preg_match('/^[A-Za-z0-9_]+_hook_info$/', $tokens[$name][1]) === 1
				) {
					$rename[$name] = $tokens[$name][1];
				}
			}
		}
		if ($rename === []) {
			return $code;
		}

		$out = '';
		foreach ($tokens as $index => $token) {
			$text = is_array($token) ? $token[1] : $token;
			$out .= isset($rename[$index]) ? $text . self::SUFFIX : $text;
		}
		$last = end($tokens);
		if (is_array($last) && in_array($last[0], [T_CLOSE_TAG, T_INLINE_HTML], true)) {
			$out .= "\n<?php\n";
		}
		foreach ($rename as $name) {
			$out .=
				"\nfunction $name() {\n" .
				"\treturn \\Drupflare\\Anachron\\Drupal\\Extension\\LegacyHookInfo::normalise({$name}" .
				self::SUFFIX .
				"());\n}\n";
		}
		return $out;
	}

	/**
	 * Finds the token index of the function name after a `function` keyword.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $function
	 *   Index of the `function` token.
	 */
	private function nameAfter(array $tokens, int $function): ?int
	{
		for ($i = $function + 1; $i < count($tokens); $i++) {
			$token = $tokens[$i];
			if (
				is_array($token) &&
				in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				continue;
			}
			if ($token === '&') {
				continue;
			}
			return is_array($token) && $token[0] === T_STRING ? $i : null;
		}
		return null;
	}
}

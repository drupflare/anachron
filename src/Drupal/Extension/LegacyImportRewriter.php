<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Points the imports and fully qualified names of removed Drupal 8 and Symfony 4 classes at their replacements.
 *
 * An import without an alias gets ` as <ShortName>`, so later references in the file still resolve.
 * Each replacement stays on its line, so the line count does not change.
 */
final class LegacyImportRewriter
{
	private const EVENTS = 'Symfony\Component\HttpKernel\Event\\';

	private const REPLACEMENTS = [
		'Drupal\Component\Utility\Unicode' => 'Drupflare\Anachron\Drupal\Compat\Unicode',
		'Drupal\Component\Plugin\ConfigurablePluginInterface' =>
			'Drupal\Component\Plugin\ConfigurableInterface',
		'Drupal\Core\Form\ConfigFormBase' => 'Drupflare\Anachron\Drupal\Form\LegacyConfigFormBase',
		self::EVENTS . 'FilterControllerEvent' => self::EVENTS . 'ControllerEvent',
		self::EVENTS . 'FilterControllerArgumentsEvent' =>
			self::EVENTS . 'ControllerArgumentsEvent',
		self::EVENTS . 'GetResponseEvent' => self::EVENTS . 'RequestEvent',
		self::EVENTS . 'FilterResponseEvent' => self::EVENTS . 'ResponseEvent',
		self::EVENTS . 'GetResponseForControllerResultEvent' => self::EVENTS . 'ViewEvent',
		self::EVENTS . 'GetResponseForExceptionEvent' => self::EVENTS . 'ExceptionEvent',
		self::EVENTS . 'PostResponseEvent' => self::EVENTS . 'TerminateEvent',
	];

	/**
	 * Rewrites the imports and fully qualified names of the replaced classes in a source.
	 *
	 * @param string $code
	 *   PHP source.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives the source when it declares a class with a replaced short name. Such a source
	 *   is returned unchanged.
	 *
	 * @return string
	 *   The rewritten source, or the same string when there is nothing to rewrite.
	 */
	public function rewrite(string $code, array &$refused = []): string
	{
		$tokens = token_get_all($code);
		$declared = $this->declaredClass($tokens);
		if ($declared !== null) {
			$refused[] = $declared;
			return $code;
		}
		$replace = [];
		foreach ($tokens as $index => $token) {
			if ($this->is($token, T_USE)) {
				$this->rewriteImport($tokens, $index, $replace);
			} elseif ($this->is($token, T_NAME_FULLY_QUALIFIED) && !isset($replace[$index])) {
				$target = self::REPLACEMENTS[substr($token[1], 1)] ?? null;
				if ($target !== null) {
					$replace[$index] = '\\' . $target;
				}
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
	 * Rewrites the names in one import statement that imports a replaced class.
	 *
	 * A closure's `use (...)` and a group import are left alone.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $use
	 *   Index of the `use` token.
	 * @param array<int, string> $replace
	 *   Replacements decided so far, extended in place.
	 */
	private function rewriteImport(array $tokens, int $use, array &$replace): void
	{
		$count = count($tokens);
		$start = $this->nextSignificant($tokens, $use);
		if ($start < $count && $this->hasType($tokens[$start], [T_FUNCTION, T_CONST])) {
			$start = $this->nextSignificant($tokens, $start);
		}
		$names = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
		if ($start >= $count || !$this->hasType($tokens[$start], $names)) {
			return;
		}
		for ($i = $start; $i < $count && $tokens[$i] !== ';'; $i++) {
			if (!$this->hasType($tokens[$i], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
				continue;
			}
			$name = ltrim($tokens[$i][1], '\\');
			if (!isset(self::REPLACEMENTS[$name])) {
				continue;
			}
			$replacement = self::REPLACEMENTS[$name];
			$next = $this->nextSignificant($tokens, $i);
			$aliased = $next < $count && $this->is($tokens[$next], T_AS);
			$replace[$i] = $aliased ? $replacement : $replacement . ' as ' . self::shortName($name);
		}
	}

	/**
	 * Finds a class declared with the short name of a replaced class.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 *
	 * @return array{line: int, reason: string}|null
	 *   The declaration, or null when the source declares none.
	 */
	private function declaredClass(array $tokens): ?array
	{
		$count = count($tokens);
		foreach ($tokens as $index => $token) {
			if (!$this->is($token, T_CLASS)) {
				continue;
			}
			$next = $this->nextSignificant($tokens, $index);
			if ($next >= $count || !$this->is($tokens[$next], T_STRING)) {
				continue;
			}
			$class = $tokens[$next][1];
			foreach (array_keys(self::REPLACEMENTS) as $full) {
				if (self::shortName($full) === $class) {
					return ['line' => $token[2], 'reason' => "declares its own class $class"];
				}
			}
		}
		return null;
	}

	/**
	 * Returns the index of the next token that is not whitespace or a comment.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index to start after.
	 *
	 * @return int
	 *   The index found, or the token count when none follows.
	 */
	private function nextSignificant(array $tokens, int $index): int
	{
		$count = count($tokens);
		for ($i = $index + 1; $i < $count; $i++) {
			if (!$this->hasType($tokens[$i], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
				return $i;
			}
		}
		return $count;
	}

	/**
	 * Checks whether a token has one of the given types.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 * @param array<int, int> $types
	 *   Token types to accept.
	 */
	private function hasType(string|array $token, array $types): bool
	{
		return is_array($token) && in_array($token[0], $types, true);
	}

	/**
	 * Checks whether a token has the given type.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 * @param int $type
	 *   The token type.
	 */
	private function is(string|array $token, int $type): bool
	{
		return $this->hasType($token, [$type]);
	}

	/**
	 * Returns the last segment of a class name.
	 */
	private static function shortName(string $name): string
	{
		return substr($name, strrpos($name, '\\') + 1);
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Php;

/**
 * Renames global functions that a legacy module defines under a name the host already defines.
 *
 * The rename covers the declaration and each plain or global-qualified call in the module's own
 * files. A string literal equal to a renamed function is renamed too, because a string is how the
 * legacy code names a callback. The exception is a string passed to a hook dispatcher, which is a
 * hook name and not a function name. Method calls, property names, class constants, namespaced
 * names and every other function keep their names. An import of a renamed function stays as
 * written and goes to the refusal list.
 *
 * Renaming keeps the line count, so a stack trace still points at the right line.
 */
final class CollisionRenamer
{
	/**
	 * Lowercased names of the hook dispatchers.
	 *
	 * @var array<int, string>
	 */
	private readonly array $dispatchers;

	/**
	 * Constructs a renamer.
	 *
	 * @param string $prefix
	 *   Prepended to each renamed function. Every file of one module gets the same prefix, so a
	 *   declaration and its calls still match.
	 * @param array<int, string> $dispatchers
	 *   Functions whose string arguments are hook names, such as `module_invoke_all`. A string
	 *   passed directly to one of them is never renamed.
	 * @param bool $forward
	 *   Rename calls and exact string names only. A declaration stays as written, and a string that
	 *   merely prefixes a name stays too, since a forwarder exists only for the whole name.
	 */
	public function __construct(
		private readonly string $prefix = 'anachron_',
		array $dispatchers = [],
		private readonly bool $forward = false,
	) {
		$this->dispatchers = array_map('strtolower', $dispatchers);
	}

	/**
	 * Renames the listed functions in every file of one module.
	 *
	 * @param array<string, string> $files
	 *   Source keyed by path inside the module.
	 * @param array<int, string> $names
	 *   Function names to rename, in any case.
	 * @param array<int, array{file: string, line: int, from: string, to: string, kind: string}> $renamed
	 *   Receives each declaration and call that was renamed. The kind is `declaration` or `call`.
	 * @param array<int, array{file: string, line: int, reason: string}> $refused
	 *   Receives each string or import that names a listed function and stays as written.
	 *
	 * @return array<string, string>
	 *   The rewritten sources, keyed like $files.
	 */
	public function rename(
		array $files,
		array $names,
		array &$renamed = [],
		array &$refused = [],
	): array {
		$targets = [];
		foreach ($names as $name) {
			$targets[strtolower($name)] = true;
		}
		$out = [];
		foreach ($files as $path => $code) {
			$out[$path] = $this->renameFile((string) $path, $code, $targets, $renamed, $refused);
		}
		return $out;
	}

	/**
	 * Renames the listed functions in one file.
	 *
	 * @param string $path
	 *   Path of the file, reported in the renamed and refused lists.
	 * @param string $code
	 *   PHP source of the file.
	 * @param array<string, true> $targets
	 *   Lowercased names to rename.
	 * @param array<int, array{file: string, line: int, from: string, to: string, kind: string}> $renamed
	 *   Receives each renamed declaration and call.
	 * @param array<int, array{file: string, line: int, reason: string}> $refused
	 *   Receives each string or import that stays as written.
	 *
	 * @return string
	 *   The rewritten source.
	 */
	private function renameFile(
		string $path,
		string $code,
		array $targets,
		array &$renamed,
		array &$refused,
	): string {
		$tokens = token_get_all($code);
		$replace = [];
		$stack = [];
		$pendingClass = false;
		foreach ($tokens as $index => $token) {
			if (
				$token === '{' ||
				(is_array($token) && $token[0] === T_CURLY_OPEN) ||
				(is_array($token) && $token[0] === T_DOLLAR_OPEN_CURLY_BRACES)
			) {
				$stack[] = $pendingClass && $token === '{' ? 'class' : 'other';
				$pendingClass = false;
				continue;
			}
			if ($token === '}') {
				array_pop($stack);
				continue;
			}
			if (!is_array($token)) {
				continue;
			}
			if (in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
				$pendingClass = !$this->follows($tokens, $index, [T_DOUBLE_COLON]);
				continue;
			}
			if ($token[0] === T_STRING) {
				$lead = '';
			} elseif (
				$token[0] === T_NAME_FULLY_QUALIFIED &&
				!str_contains(substr($token[1], 1), '\\')
			) {
				$lead = '\\';
			} else {
				continue;
			}
			$bare = substr($token[1], strlen($lead));
			if (!isset($targets[strtolower($bare)])) {
				continue;
			}
			if (
				$this->follows($tokens, $index, [
					T_OBJECT_OPERATOR,
					T_NULLSAFE_OBJECT_OPERATOR,
					T_DOUBLE_COLON,
					T_NEW,
					T_CONST,
					T_NS_SEPARATOR,
				])
			) {
				continue;
			}
			$next = $this->neighbour($tokens, $index, 1);
			$nextText = $next === null ? '' : $this->text($tokens[$next]);
			if (
				$this->follows($tokens, $index, [T_FUNCTION]) ||
				$this->afterAmpersandFunction($tokens, $index)
			) {
				if (in_array('class', $stack, true)) {
					continue;
				}
				if ($nextText !== '(') {
					$refused[] = [
						'file' => $path,
						'line' => $token[2],
						'reason' => 'import of a renamed function',
					];
					continue;
				}
				if ($this->forward) {
					continue;
				}
				$kind = 'declaration';
			} elseif ($nextText === '(') {
				$kind = 'call';
			} else {
				continue;
			}
			$to = $lead . $this->prefix . $bare;
			$replace[$index] = $to;
			$renamed[] = [
				'file' => $path,
				'line' => $token[2],
				'from' => $lead . $bare,
				'to' => $to,
				'kind' => $kind,
			];
		}
		$this->renameStrings($path, $tokens, $targets, $replace, $renamed, $refused);
		$out = '';
		foreach ($tokens as $index => $token) {
			$out .= $replace[$index] ?? $this->text($token);
		}
		return $out;
	}

	/**
	 * Renames each string literal that names a renamed function, except a hook name.
	 *
	 * @param string $path
	 *   Path of the file, reported in the renamed and refused lists.
	 * @param array<int, array{int, string, int}|string> $tokens
	 *   Tokens from token_get_all().
	 * @param array<string, true> $targets
	 *   Lowercased names to rename.
	 * @param array<int, string> $replace
	 *   Replacement text keyed by token index; this pass adds the strings it renames.
	 * @param array<int, array{file: string, line: int, from: string, to: string, kind: string}> $renamed
	 *   Receives each renamed string.
	 * @param array<int, array{file: string, line: int, reason: string}> $refused
	 *   Receives each string that names a renamed function and stays as written.
	 */
	private function renameStrings(
		string $path,
		array $tokens,
		array $targets,
		array &$replace,
		array &$renamed,
		array &$refused,
	): void {
		foreach ($tokens as $index => $token) {
			if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
				continue;
			}
			$quote = $token[1][0];
			$bare = substr($token[1], 1, -1);
			$prefixOnly =
				!$this->forward && $this->prefixesTarget($tokens, $index, $bare, $targets);
			if (!isset($targets[strtolower($bare)]) && !$prefixOnly) {
				continue;
			}
			if ($this->inDispatcherCall($tokens, $index)) {
				$refused[] = [
					'file' => $path,
					'line' => $token[2],
					'reason' => 'hook name passed to a hook dispatcher',
				];
				continue;
			}
			$to = $quote . $this->prefix . $bare . $quote;
			$replace[$index] = $to;
			$renamed[] = [
				'file' => $path,
				'line' => $token[2],
				'from' => $token[1],
				'to' => $to,
				'kind' => 'string',
			];
		}
	}

	/**
	 * Tells whether a string is the left side of a concatenation that builds a renamed function name.
	 *
	 * Drupal 7 code builds names such as `'views_schema_' . $version` and tests them with
	 * `function_exists()`. The literal must end in an underscore, have at least two underscores,
	 * and be the start of a renamed name.
	 *
	 * @param array<int, mixed> $tokens
	 *   Tokens from token_get_all().
	 * @param int $index
	 *   Index of the string token.
	 * @param string $bare
	 *   The literal without its quotes.
	 * @param array<string, true> $targets
	 *   Lowercased names to rename.
	 *
	 * @return bool
	 *   True when the literal is a concatenated prefix of a renamed function.
	 */
	private function prefixesTarget(array $tokens, int $index, string $bare, array $targets): bool
	{
		$lower = strtolower($bare);
		if (!str_ends_with($lower, '_') || substr_count($lower, '_') < 2) {
			return false;
		}
		$next = $this->neighbour($tokens, $index, 1);
		if ($next === null || $this->text($tokens[$next]) !== '.') {
			return false;
		}
		foreach ($targets as $name => $unused) {
			if (str_starts_with($name, $lower)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Tells whether a token sits directly in the argument list of a hook dispatcher.
	 *
	 * The nearest open parenthesis decides. An array literal is transparent, so a string inside
	 * one is judged by the call that holds the array. Any other enclosing construct ends the search.
	 *
	 * @param array<int, mixed> $tokens
	 *   Tokens from token_get_all().
	 * @param int $index
	 *   Index of the string token.
	 *
	 * @return bool
	 *   True when the nearest enclosing call is one of the dispatchers.
	 */
	private function inDispatcherCall(array $tokens, int $index): bool
	{
		$depth = 0;
		for ($i = $index - 1; $i >= 0; $i--) {
			$text = $this->text($tokens[$i]);
			if ($text === ')') {
				$depth++;
				continue;
			}
			if ($text === ';' || $text === '{' || $text === '}') {
				return false;
			}
			if ($text !== '(') {
				continue;
			}
			if ($depth > 0) {
				$depth--;
				continue;
			}
			$callee = $this->neighbour($tokens, $i, -1);
			if ($callee === null || !is_array($tokens[$callee])) {
				return false;
			}
			if ($tokens[$callee][0] === T_ARRAY) {
				continue;
			}
			return $tokens[$callee][0] === T_STRING &&
				in_array(strtolower($tokens[$callee][1]), $this->dispatchers, true);
		}
		return false;
	}

	/**
	 * Tells whether the nearest significant token before a token is one of the given kinds.
	 *
	 * @param array<int, mixed> $tokens
	 *   Tokens from token_get_all().
	 * @param int $index
	 *   Index of the token.
	 * @param array<int, int> $kinds
	 *   Token kinds to match.
	 *
	 * @return bool
	 *   True when the previous significant token has one of the kinds.
	 */
	private function follows(array $tokens, int $index, array $kinds): bool
	{
		$before = $this->neighbour($tokens, $index, -1);
		return $before !== null &&
			is_array($tokens[$before]) &&
			in_array($tokens[$before][0], $kinds, true);
	}

	/**
	 * Tells whether a token is the name of a function declaration, past an optional reference sign.
	 *
	 * @param array<int, mixed> $tokens
	 *   Tokens from token_get_all().
	 * @param int $index
	 *   Index of the name token.
	 *
	 * @return bool
	 *   True when the name follows the function keyword, with or without an ampersand between.
	 */
	private function afterAmpersandFunction(array $tokens, int $index): bool
	{
		$before = $this->neighbour($tokens, $index, -1);
		while ($before !== null && $this->text($tokens[$before]) === '&') {
			$before = $this->neighbour($tokens, $before, -1);
		}
		return $before !== null && is_array($tokens[$before]) && $tokens[$before][0] === T_FUNCTION;
	}

	/**
	 * Finds the nearest significant token in one direction.
	 *
	 * @param array<int, mixed> $tokens
	 *   Tokens from token_get_all().
	 * @param int $index
	 *   Index to start from, which is not itself returned.
	 * @param int $step
	 *   Search forward with 1, backward with -1.
	 *
	 * @return int|null
	 *   Index of the token, or null when none is left in that direction.
	 */
	private function neighbour(array $tokens, int $index, int $step): ?int
	{
		for ($i = $index + $step; $i >= 0 && $i < count($tokens); $i += $step) {
			$token = $tokens[$i];
			if (
				is_array($token) &&
				in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				continue;
			}
			return $i;
		}
		return null;
	}

	/**
	 * Returns the source text of a token.
	 *
	 * @param mixed $token
	 *   A token from token_get_all().
	 *
	 * @return string
	 *   The text the token was read from.
	 */
	private function text(mixed $token): string
	{
		return is_array($token) ? $token[1] : (string) $token;
	}
}

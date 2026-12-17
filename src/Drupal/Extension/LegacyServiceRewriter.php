<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Points a service override at `callable_resolver` where core now types the argument.
 *
 * Drupal 10.1 types the fifth argument of `MenuLinkTree` as `CallableResolver`, so a module that
 * replaces `menu.link_tree` with a hard-coded argument list has to pass `callable_resolver`. The
 * PHP rewrite applies to a whole file: a source that names a ruled service id as a quoted string
 * has every matching `Reference` changed, including one meant for another service.
 */
final class LegacyServiceRewriter
{
	/**
	 * Service id => [argument from => argument to].
	 */
	private const RULES = [
		'menu.link_tree' => ['controller_resolver' => 'callable_resolver'],
	];

	/**
	 * Rewrites the reference arguments of a PHP source that names a ruled service id.
	 *
	 * @param string $code
	 *   PHP source.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Each `new Reference()` whose argument is not a string literal, in a source that names a
	 *   ruled id. Such a call may name the service, so it is left as written.
	 *
	 * @return string
	 *   The source with each matching argument's text swapped and its quotes kept, or the same
	 *   string when no ruled id is named or nothing matches.
	 */
	public function rewritePhp(string $code, array &$refused = []): string
	{
		$tokens = token_get_all($code);
		$map = [];
		foreach ($tokens as $token) {
			if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
				$map = array_merge($map, self::RULES[substr($token[1], 1, -1)] ?? []);
			}
		}
		if ($map === []) {
			return $code;
		}
		$replace = [];
		foreach ($tokens as $index => $token) {
			if (!is_array($token) || $token[0] !== T_NEW) {
				continue;
			}
			$class = $this->next($tokens, $index);
			if ($class < 0 || !$this->isReferenceClass($tokens[$class])) {
				continue;
			}
			$open = $this->next($tokens, $class);
			if (!isset($tokens[$open]) || $tokens[$open] !== '(') {
				continue;
			}
			$argument = $this->next($tokens, $open);
			$literal =
				isset($tokens[$argument]) &&
				is_array($tokens[$argument]) &&
				$tokens[$argument][0] === T_CONSTANT_ENCAPSED_STRING;
			if (!$literal) {
				$refused[] = [
					'line' => $token[2],
					'reason' => 'the reference argument is not a string literal',
				];
				continue;
			}
			$name = substr($tokens[$argument][1], 1, -1);
			if (isset($map[$name])) {
				$quote = $tokens[$argument][1][0];
				$replace[$argument] = $quote . $map[$name] . $quote;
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
	 * Rewrites the arguments of a ruled service in a `*.services.yml` text.
	 *
	 * A ruled service is the block of one service key and the lines indented under it. Inside its
	 * `arguments` list each reference is swapped; a reference anywhere else in the block is
	 * refused. Comment and blank lines are left alone.
	 *
	 * @param string $yaml
	 *   The services file text.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Each reference to a ruled argument that sits outside the arguments list, by line.
	 *
	 * @return string
	 *   The text with the matching references swapped, or the same text when nothing matches.
	 */
	public function rewriteYaml(string $yaml, array &$refused = []): string
	{
		$lines = explode("\n", $yaml);
		$rule = null;
		$service = 0;
		$arguments = null;
		foreach ($lines as $index => $line) {
			if (preg_match('/^\s*(#|$)/', $line)) {
				continue;
			}
			preg_match('/^\s*/', $line, $leading);
			$indent = strlen($leading[0]);
			if ($rule !== null && $indent <= $service) {
				$rule = null;
				$arguments = null;
			}
			if ($rule === null) {
				foreach (self::RULES as $id => $candidate) {
					$key = '/^(\s*)(["\']?)' . preg_quote($id, '/') . '\2\s*:/';
					if (preg_match($key, $line, $match)) {
						$rule = $candidate;
						$service = strlen($match[1]);
						break;
					}
				}
				continue;
			}
			$inArguments =
				$arguments !== null &&
				($indent > $arguments || ($indent === $arguments && preg_match('/^\s*-/', $line)));
			if (!$inArguments) {
				$arguments = null;
			}
			if (!$inArguments && preg_match('/^(\s*)arguments\s*:/', $line, $match)) {
				$arguments = strlen($match[1]);
				$inArguments = true;
			}
			foreach ($rule as $from => $to) {
				$pattern = '/(["\']?)@' . preg_quote($from, '/') . '\b\1/';
				if (!preg_match($pattern, $line)) {
					continue;
				}
				if ($inArguments) {
					$line = preg_replace($pattern, '$1@' . $to . '$1', $line);
				} else {
					$refused[] = [
						'line' => $index + 1,
						'reason' => 'the reference is outside the service arguments',
					];
				}
			}
			$lines[$index] = $line;
		}
		return implode("\n", $lines);
	}

	/**
	 * Checks whether a token names the Symfony `Reference` class.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token after `new`.
	 *
	 * @return bool
	 *   True for a name whose last segment is `Reference`, with or without a leading backslash, in
	 *   any letter case.
	 */
	private function isReferenceClass(string|array $token): bool
	{
		$names = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
		if (!is_array($token) || !in_array($token[0], $names, true)) {
			return false;
		}
		$name = strtolower($token[1]);
		return $name === 'reference' || str_ends_with($name, '\\reference');
	}

	/**
	 * Finds the next token after an index that is not whitespace or a comment.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   The index to start after.
	 *
	 * @return int
	 *   The index found, or -1 at the end of the list.
	 */
	private function next(array $tokens, int $index): int
	{
		$skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
		for ($k = $index + 1; $k < count($tokens); $k++) {
			if (!is_array($tokens[$k]) || !in_array($tokens[$k][0], $skip, true)) {
				return $k;
			}
		}
		return -1;
	}
}

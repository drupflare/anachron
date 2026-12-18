<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Php;

/**
 * Drops the type of a method parameter that a parent in the same tree leaves untyped.
 *
 * PHP 7 raised a warning when a method narrowed the type of a parameter its parent declared with
 * no type. PHP 8 makes it a fatal error, so the whole class fails to load. The parameter's
 * contract is the parent's, so the child loses its type and keeps its default. Types are
 * single-line, so the rewrite never changes a line count.
 *
 * A parent outside the indexed tree is not read, and a constructor, a private method and a
 * parameter whose type is parenthesised are left alone.
 */
final class ParameterTypeRewriter
{
	private const NAME_TOKENS = [
		T_STRING,
		T_NAME_QUALIFIED,
		T_NAME_FULLY_QUALIFIED,
		T_NAME_RELATIVE,
	];

	private const SPACE = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

	private const SKIPPED_IN_TYPE = [
		T_WHITESPACE,
		T_COMMENT,
		T_DOC_COMMENT,
		T_ELLIPSIS,
		T_PUBLIC,
		T_PROTECTED,
		T_PRIVATE,
		T_READONLY,
		T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG,
	];

	/**
	 * Lists the classes and interfaces of one source string with their method parameter types.
	 *
	 * Merge the result for every file of a tree and pass it to `rewrite()`.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return array<string, array{parents: list<string>, methods: array<string, list<bool>>}>
	 *   Keyed by fully qualified name; each method maps its lowercase name to one flag per
	 *   parameter, true when the parameter has a type.
	 */
	public function index(string $code): array
	{
		$tokens = token_get_all($code);
		$out = [];
		foreach ($this->declarations($tokens) as $declaration) {
			$methods = [];
			foreach ($this->methods($tokens, $declaration) as $method) {
				if (!$method['private']) {
					$methods[strtolower($method['name'])] = array_map(
						static fn(array $param): bool => $param['typed'],
						$method['params'],
					);
				}
			}
			$out[$declaration['fqn']] = [
				'parents' => $declaration['parents'],
				'methods' => $methods,
			];
		}
		return $out;
	}

	/**
	 * Removes the parameter types a parent leaves untyped.
	 *
	 * @param string $code
	 *   PHP source.
	 * @param array<string, array{parents: list<string>, methods: array<string, list<bool>>}> $index
	 *   The declarations of the whole tree, from `index()`.
	 *
	 * @return string
	 *   The source with the types removed, or the same string when none needed removing.
	 */
	public function rewrite(string $code, array $index): string
	{
		$tokens = token_get_all($code);
		$remove = [];
		foreach ($this->declarations($tokens) as $declaration) {
			if ($declaration['parents'] === []) {
				continue;
			}
			foreach ($this->methods($tokens, $declaration) as $method) {
				$name = strtolower($method['name']);
				if ($method['private'] || $name === '__construct') {
					continue;
				}
				foreach ($method['params'] as $position => $param) {
					if (
						$param['remove'] !== [] &&
						$this->parentLeavesUntyped($declaration['fqn'], $name, $position, $index)
					) {
						foreach ($param['remove'] as $at) {
							$remove[$at] = true;
						}
					}
				}
			}
		}
		if ($remove === []) {
			return $code;
		}

		$out = '';
		foreach ($tokens as $at => $token) {
			if (!isset($remove[$at])) {
				$out .= is_array($token) ? $token[1] : $token;
			}
		}
		return $out;
	}

	/**
	 * Tells whether any ancestor declares a method with no type at a parameter position.
	 *
	 * @param string $fqn
	 *   The class whose ancestors are searched.
	 * @param string $method
	 *   Lowercase method name.
	 * @param int $position
	 *   Zero-based parameter position.
	 * @param array<string, array{parents: list<string>, methods: array<string, list<bool>>}> $index
	 *   The declarations of the whole tree.
	 *
	 * @return bool
	 *   True when an ancestor in the tree has the parameter and gives it no type.
	 */
	private function parentLeavesUntyped(
		string $fqn,
		string $method,
		int $position,
		array $index,
	): bool {
		$queue = $index[$fqn]['parents'] ?? [];
		$seen = [$fqn => true];
		while ($queue !== []) {
			$name = array_shift($queue);
			if (isset($seen[$name]) || !isset($index[$name])) {
				continue;
			}
			$seen[$name] = true;
			$flags = $index[$name]['methods'][$method] ?? null;
			if ($flags !== null && ($flags[$position] ?? true) === false) {
				return true;
			}
			array_push($queue, ...$index[$name]['parents']);
		}
		return false;
	}

	/**
	 * Finds every named class and interface in a token list.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 *
	 * @return list<array{fqn: string, parents: list<string>, open: int, close: int}>
	 *   One entry per declaration, with the indexes of its body braces.
	 */
	private function declarations(array $tokens): array
	{
		$out = [];
		$namespace = '';
		$imports = [];
		$bodies = [];
		$count = count($tokens);
		for ($i = 0; $i < $count; $i++) {
			$token = $tokens[$i];
			if (!is_array($token)) {
				continue;
			}
			while ($bodies !== [] && $i > end($bodies)) {
				array_pop($bodies);
			}
			if ($token[0] === T_NAMESPACE) {
				$next = $this->next($tokens, $i);
				if (
					$next !== null &&
					in_array($tokens[$next][0] ?? null, self::NAME_TOKENS, true)
				) {
					$namespace = ltrim($tokens[$next][1], '\\');
					$imports = [];
				} elseif ($next !== null && $tokens[$next] === '{') {
					$namespace = '';
					$imports = [];
				}
			} elseif ($token[0] === T_USE && $bodies === []) {
				$this->readImport($tokens, $i, $imports);
			} elseif (in_array($token[0], [T_CLASS, T_INTERFACE], true)) {
				$declaration = $this->readDeclaration($tokens, $i, $namespace, $imports);
				if ($declaration !== null) {
					$out[] = $declaration;
					$bodies[] = $declaration['close'];
				}
			}
		}
		return $out;
	}

	/**
	 * Reads one class or interface header that starts at its keyword.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   Index of the class or interface keyword.
	 * @param string $namespace
	 *   The current namespace.
	 * @param array<string, string> $imports
	 *   Imported names, keyed by lowercase alias.
	 *
	 * @return array{fqn: string, parents: list<string>, open: int, close: int}|null
	 *   The declaration, or null for a `Name::class` constant, an anonymous class or a header
	 *   that does not parse.
	 */
	private function readDeclaration(
		array $tokens,
		int $at,
		string $namespace,
		array $imports,
	): ?array {
		$before = $this->previous($tokens, $at);
		if ($before >= 0 && is_array($tokens[$before]) && $tokens[$before][0] === T_DOUBLE_COLON) {
			return null;
		}
		$name = $this->next($tokens, $at);
		if ($name === null || !is_array($tokens[$name]) || $tokens[$name][0] !== T_STRING) {
			return null;
		}
		$fqn = $namespace === '' ? $tokens[$name][1] : $namespace . '\\' . $tokens[$name][1];
		$parents = [];
		$reading = false;
		for ($k = $name + 1, $count = count($tokens); $k < $count; $k++) {
			$token = $tokens[$k];
			if ($token === '{') {
				$close = $this->matching($tokens, $k, '{', '}');
				return $close === null
					? null
					: ['fqn' => $fqn, 'parents' => $parents, 'open' => $k, 'close' => $close];
			}
			if (!is_array($token)) {
				continue;
			}
			if (in_array($token[0], [T_EXTENDS, T_IMPLEMENTS], true)) {
				$reading = true;
			} elseif ($reading && in_array($token[0], self::NAME_TOKENS, true)) {
				$parents[] = $this->resolve($token, $namespace, $imports);
			}
		}
		return null;
	}

	/**
	 * Records the name a top-level `use` statement imports; a group or list import is not read.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   Index of the use keyword.
	 * @param array<string, string> $imports
	 *   Imported names, keyed by lowercase alias; updated in place.
	 */
	private function readImport(array $tokens, int $at, array &$imports): void
	{
		$next = $this->next($tokens, $at);
		if (
			$next === null ||
			!is_array($tokens[$next]) ||
			!in_array($tokens[$next][0], self::NAME_TOKENS, true)
		) {
			return;
		}
		$name = ltrim($tokens[$next][1], '\\');
		$alias = null;
		for ($k = $next + 1, $count = count($tokens); $k < $count && $tokens[$k] !== ';'; $k++) {
			if ($tokens[$k] === ',' || $tokens[$k] === '{') {
				return;
			}
			if (
				is_array($tokens[$k]) &&
				$tokens[$k][0] === T_STRING &&
				$this->previousIs($tokens, $k, T_AS)
			) {
				$alias = $tokens[$k][1];
			}
		}
		$last = strrpos($name, '\\');
		$alias ??= $last === false ? $name : substr($name, $last + 1);
		$imports[strtolower($alias)] = $name;
	}

	/**
	 * Resolves a class name token to a fully qualified name without a leading backslash.
	 *
	 * @param array{int, string, int} $token
	 *   A name token.
	 * @param string $namespace
	 *   The current namespace.
	 * @param array<string, string> $imports
	 *   Imported names, keyed by lowercase alias.
	 *
	 * @return string
	 *   The resolved name.
	 */
	private function resolve(array $token, string $namespace, array $imports): string
	{
		$name = $token[1];
		if ($token[0] === T_NAME_FULLY_QUALIFIED) {
			return ltrim($name, '\\');
		}
		if ($token[0] === T_NAME_RELATIVE) {
			$rest = substr($name, strlen('namespace\\'));
			return $namespace === '' ? $rest : $namespace . '\\' . $rest;
		}
		$first = strstr($name, '\\', true);
		$head = $first === false ? $name : $first;
		if (isset($imports[strtolower($head)])) {
			return $imports[strtolower($head)] .
				($first === false ? '' : substr($name, strlen($head)));
		}
		return $namespace === '' ? $name : $namespace . '\\' . $name;
	}

	/**
	 * Lists the methods declared directly in a body with their parameters.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{fqn: string, parents: list<string>, open: int, close: int} $declaration
	 *   The class or interface.
	 *
	 * @return list<array{name: string, private: bool, params: list<array{typed: bool, remove: list<int>}>}>
	 *   One entry per method that has a name and a parameter list.
	 */
	private function methods(array $tokens, array $declaration): array
	{
		$out = [];
		$depth = 0;
		for ($i = $declaration['open'] + 1; $i < $declaration['close']; $i++) {
			$token = $tokens[$i];
			if (
				$token === '{' ||
				(is_array($token) &&
					in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
			) {
				$depth++;
			} elseif ($token === '}') {
				$depth--;
			} elseif ($depth === 0 && is_array($token) && $token[0] === T_FUNCTION) {
				$name = $this->next($tokens, $i);
				if (
					$name !== null &&
					is_array($tokens[$name]) &&
					$tokens[$name][0] === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG
				) {
					$name = $this->next($tokens, $name);
				}
				if ($name === null || !is_array($tokens[$name]) || $tokens[$name][0] !== T_STRING) {
					continue;
				}
				$open = $this->next($tokens, $name);
				$close =
					$open === null || $tokens[$open] !== '('
						? null
						: $this->matching($tokens, $open, '(', ')');
				if ($open === null || $close === null) {
					continue;
				}
				$out[] = [
					'name' => $tokens[$name][1],
					'private' => $this->isPrivate($tokens, $i),
					'params' => $this->params($tokens, $open, $close),
				];
			}
		}
		return $out;
	}

	/**
	 * Tells whether the modifiers before a function keyword include private.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $function
	 *   Index of the function keyword.
	 *
	 * @return bool
	 *   True for a private method.
	 */
	private function isPrivate(array $tokens, int $function): bool
	{
		$modifiers = [...self::SPACE, T_PUBLIC, T_PROTECTED, T_STATIC, T_ABSTRACT, T_FINAL];
		for ($k = $function - 1; $k >= 0; $k--) {
			$token = $tokens[$k];
			if (!is_array($token)) {
				return false;
			}
			if ($token[0] === T_PRIVATE) {
				return true;
			}
			if (!in_array($token[0], $modifiers, true)) {
				return false;
			}
		}
		return false;
	}

	/**
	 * Reads each parameter's type and the token indexes that make it up.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the opening parenthesis of the parameter list.
	 * @param int $close
	 *   Index of the closing parenthesis.
	 *
	 * @return list<array{typed: bool, remove: list<int>}>
	 *   One entry per parameter. `remove` holds the tokens to drop and is empty when the
	 *   parameter has no type or its type cannot be dropped safely.
	 */
	private function params(array $tokens, int $open, int $close): array
	{
		$out = [];
		$start = $open + 1;
		$depth = 0;
		for ($k = $open + 1; $k <= $close; $k++) {
			$token = $tokens[$k];
			if (
				$token === '(' ||
				$token === '[' ||
				$token === '{' ||
				(is_array($token) && $token[0] === T_ATTRIBUTE)
			) {
				$depth++;
			} elseif (($token === ')' || $token === ']' || $token === '}') && $k < $close) {
				$depth--;
			}
			if (($token === ',' && $depth === 0) || $k === $close) {
				$param = $this->param($tokens, $start, $k);
				if ($param !== null) {
					$out[] = $param;
				}
				$start = $k + 1;
			}
		}
		return $out;
	}

	/**
	 * Reads one parameter between two indexes.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $from
	 *   Index of the first token of the parameter.
	 * @param int $to
	 *   Index after the last token of the parameter.
	 *
	 * @return array{typed: bool, remove: list<int>}|null
	 *   The parameter, or null for an empty slot such as the one after a trailing comma.
	 */
	private function param(array $tokens, int $from, int $to): ?array
	{
		$depth = 0;
		$types = [];
		$complex = false;
		for ($k = $from; $k < $to; $k++) {
			$token = $tokens[$k];
			if (is_array($token) && $token[0] === T_VARIABLE && $depth === 0) {
				if ($types === []) {
					return ['typed' => false, 'remove' => []];
				}
				return [
					'typed' => true,
					'remove' => $complex ? [] : $this->removal($tokens, $types, $k),
				];
			}
			if (
				$token === '(' ||
				$token === '[' ||
				(is_array($token) && $token[0] === T_ATTRIBUTE)
			) {
				$complex = $complex || $token === '(';
				$depth++;
			} elseif ($token === ')' || $token === ']') {
				$depth--;
			} elseif (
				$depth === 0 &&
				!(is_array($token) && in_array($token[0], self::SKIPPED_IN_TYPE, true))
			) {
				$types[] = $k;
			}
		}
		return null;
	}

	/**
	 * Lists the tokens to drop for a type, with the space after it when that space has no newline.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param non-empty-list<int> $types
	 *   Indexes of the tokens that make up the type.
	 * @param int $variable
	 *   Index of the parameter's variable.
	 *
	 * @return list<int>
	 *   The token indexes to remove.
	 */
	private function removal(array $tokens, array $types, int $variable): array
	{
		$remove = $types;
		$last = $types[count($types) - 1];
		for ($k = $types[0]; $k <= $last; $k++) {
			$remove[] = $k;
		}
		for ($k = $last + 1; $k < $variable && $this->isSpace($tokens[$k]); $k++) {
			$remove[] = $k;
		}
		return array_values(
			array_unique(
				array_filter(
					$remove,
					fn(int $at): bool => !$this->isSpace($tokens[$at]) ||
						!str_contains($tokens[$at][1], "\n"),
				),
			),
		);
	}

	/**
	 * Tells whether a token is whitespace.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 *
	 * @return bool
	 *   True for a whitespace token.
	 */
	private function isSpace(string|array $token): bool
	{
		return is_array($token) && $token[0] === T_WHITESPACE;
	}

	/**
	 * Finds the token that closes the one at an index.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the opening token.
	 * @param string $up
	 *   The opening character.
	 * @param string $down
	 *   The closing character.
	 *
	 * @return int|null
	 *   Index of the matching closing token, or null when they never balance.
	 */
	private function matching(array $tokens, int $open, string $up, string $down): ?int
	{
		$interpolation = [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];
		$depth = 0;
		for ($k = $open, $count = count($tokens); $k < $count; $k++) {
			$token = $tokens[$k];
			if (
				$token === $up ||
				(is_array($token) && $up === '{' && in_array($token[0], $interpolation, true))
			) {
				$depth++;
			} elseif ($token === $down) {
				$depth--;
				if ($depth === 0) {
					return $k;
				}
			}
		}
		return null;
	}

	/**
	 * Finds the nearest token after an index that is not whitespace or a comment.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index to search after.
	 *
	 * @return int|null
	 *   The index found, or null at the end of the list.
	 */
	private function next(array $tokens, int $index): ?int
	{
		for ($k = $index + 1, $count = count($tokens); $k < $count; $k++) {
			if (!is_array($tokens[$k]) || !in_array($tokens[$k][0], self::SPACE, true)) {
				return $k;
			}
		}
		return null;
	}

	/**
	 * Finds the nearest token before an index that is not whitespace or a comment.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index to search before.
	 *
	 * @return int
	 *   The index found, or -1 when only whitespace precedes it.
	 */
	private function previous(array $tokens, int $index): int
	{
		for ($k = $index - 1; $k >= 0; $k--) {
			if (!is_array($tokens[$k]) || !in_array($tokens[$k][0], self::SPACE, true)) {
				return $k;
			}
		}
		return -1;
	}

	/**
	 * Tells whether the token before an index is of a given kind.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index to look before.
	 * @param int $kind
	 *   A token constant.
	 *
	 * @return bool
	 *   True when the previous significant token has that kind.
	 */
	private function previousIs(array $tokens, int $index, int $kind): bool
	{
		$before = $this->previous($tokens, $index);
		return $before >= 0 && is_array($tokens[$before]) && $tokens[$before][0] === $kind;
	}
}

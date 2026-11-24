<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Php;

/**
 * Adds the return types PHP now requires on methods that override a typed parent.
 *
 * Code written before a parent gained a return type fails to load with "Declaration must be
 * compatible". The rewriter finds class methods that a table of known signatures covers and
 * inserts the missing return type after the parameter list. It never changes a line count, and
 * it leaves a method alone when it cannot show the type is right.
 *
 * A method is covered when the class chain reaches a class in the table, or the class
 * implements a PHP interface from the table and every ancestor is known. A chain that leaves the
 * file through a parent nobody indexed is not guessed at: the method is refused by name.
 */
final class ReturnTypeRewriter
{
	/**
	 * The return types PHP's own interfaces carry, for a class with no typed ancestor.
	 */
	private const INTERFACES = [
		'ArrayAccess' => [
			'offsetexists' => 'bool',
			'offsetget' => 'mixed',
			'offsetset' => 'void',
			'offsetunset' => 'void',
		],
		'Iterator' => [
			'current' => 'mixed',
			'key' => 'mixed',
			'next' => 'void',
			'rewind' => 'void',
			'valid' => 'bool',
		],
		'IteratorAggregate' => ['getiterator' => '\Traversable'],
		'Countable' => ['count' => 'int'],
		'JsonSerializable' => ['jsonserialize' => 'mixed'],
	];

	/**
	 * Parameter counts of the methods the table covers.
	 */
	private const ARITY = [
		'offsetexists' => 1,
		'offsetget' => 1,
		'offsetset' => 2,
		'offsetunset' => 1,
		'getiterator' => 0,
		'count' => 0,
		'jsonserialize' => 0,
		'current' => 0,
		'key' => 0,
		'next' => 0,
		'rewind' => 0,
		'valid' => 0,
		'normalize' => 3,
	];

	/**
	 * Core functions whose result is always an array, which a return can rely on.
	 */
	private const ARRAY_FUNCTIONS = [
		'array_change_key_case',
		'array_chunk',
		'array_column',
		'array_combine',
		'array_count_values',
		'array_diff',
		'array_diff_assoc',
		'array_diff_key',
		'array_fill',
		'array_fill_keys',
		'array_filter',
		'array_flip',
		'array_intersect',
		'array_intersect_assoc',
		'array_intersect_key',
		'array_keys',
		'array_map',
		'array_merge',
		'array_merge_recursive',
		'array_pad',
		'array_replace',
		'array_replace_recursive',
		'array_reverse',
		'array_slice',
		'array_splice',
		'array_unique',
		'array_values',
	];

	/**
	 * Parent types a wider declared type can be narrowed to, keyed by the cast token that proves each.
	 */
	private const CASTS = [
		T_ARRAY_CAST => 'array',
		T_BOOL_CAST => 'bool',
		T_INT_CAST => 'int',
		T_STRING_CAST => 'string',
	];

	private const NAME_TOKENS = [
		T_STRING,
		T_NAME_QUALIFIED,
		T_NAME_FULLY_QUALIFIED,
		T_NAME_RELATIVE,
	];

	/**
	 * The ancestor table with lowercase method names.
	 *
	 * @var array<string, array<string, string>>
	 */
	private array $typed;

	/**
	 * Builds a rewriter for a table of ancestor classes.
	 *
	 * @param array<string, array<string, string>> $typed
	 *   Return types that library classes declare, by fully qualified class name and method name.
	 *   A subclass must return a subtype of these, so each entry names the exact type.
	 * @param array<string, string> $parents
	 *   Library classes that extend a table class without redeclaring its methods, mapped to their
	 *   parent. A class that reaches a table class through one missing here is refused as
	 *   unresolved.
	 */
	public function __construct(array $typed = [], private readonly array $parents = [])
	{
		$this->typed = array_map('array_change_key_case', $typed);
	}

	/**
	 * Lists the classes in a source string with their parent and interfaces.
	 *
	 * Feed the result for every file of a module to `rewrite()` so a class that extends another
	 * class of the same module resolves through it.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return array<string, array{extends: string|null, implements: list<string>}>
	 *   Named classes keyed by fully qualified name, without a leading backslash.
	 */
	public function index(string $code): array
	{
		$out = [];
		foreach ($this->classes(token_get_all($code)) as $class) {
			if ($class['fqn'] !== null) {
				$out[$class['fqn']] = [
					'extends' => $class['extends'],
					'implements' => $class['implements'],
				];
			}
		}
		return $out;
	}

	/**
	 * Adds the missing return types to the methods the table covers.
	 *
	 * @param string $code
	 *   PHP source.
	 * @param array<string, array{extends: string|null, implements: list<string>}> $index
	 *   Classes of the rest of the module, from `index()`.
	 * @param array<int, array{class: string, method: string, line: int, reason: string}> $refusals
	 *   Receives one entry for each method the table names that was left alone for a reason.
	 *
	 * @param-out array<int, array{class: string, method: string, line: int, reason: string}> $refusals
	 *
	 * @return string
	 *   The source with return types added, or the same string when nothing needed one.
	 */
	public function rewrite(string $code, array $index = [], array &$refusals = []): string
	{
		$tokens = token_get_all($code);
		$classes = $this->classes($tokens);
		$known = $index;
		foreach ($classes as $class) {
			if ($class['fqn'] !== null) {
				$known[$class['fqn']] = [
					'extends' => $class['extends'],
					'implements' => $class['implements'],
				];
			}
		}

		$insert = [];
		$replace = [];
		foreach ($classes as $class) {
			foreach ($this->methods($tokens, $class) as $method) {
				$name = strtolower($method['name']);
				if (!isset(self::ARITY[$name]) || $method['static']) {
					continue;
				}
				$why = null;
				$crossed = false;
				$type = $this->signature($class, $name, $known, $why, $crossed);
				if ($method['typed']) {
					$wider =
						$type === null ? null : $this->widerThan($tokens, $method, $type, $name);
					if ($wider === null) {
						continue;
					}
					$parent = ltrim((string) $type, '\\');
					$why = $this->narrowConflict($tokens, $method, $name, $parent, !$crossed);
					if ($why === null) {
						$replace += $this->narrowing(
							$tokens,
							$method['declared'] ?? [0, 0],
							$parent,
						);
					} else {
						$refusals[] = [
							'class' => $class['fqn'] ?? 'class@anonymous',
							'method' => $method['name'],
							'line' => $method['line'],
							'reason' => sprintf(
								'the declared type %s is wider than the parent type %s and %s',
								$wider,
								$parent,
								$why,
							),
						];
					}
					continue;
				}
				if ($type === null && $why === null) {
					continue;
				}
				$why ??= $this->refusal($tokens, $method, $name, $type);
				if ($why !== null) {
					$refusals[] = [
						'class' => $class['fqn'] ?? 'class@anonymous',
						'method' => $method['name'],
						'line' => $method['line'],
						'reason' => $why,
					];
					continue;
				}
				$insert[$method['close']] = ': ' . $type;
			}
		}
		if ($insert === [] && $replace === []) {
			return $code;
		}

		$out = '';
		foreach ($tokens as $at => $token) {
			$out .= $replace[$at] ?? (is_array($token) ? $token[1] : $token);
			$out .= $insert[$at] ?? '';
		}
		return $out;
	}

	/**
	 * Finds every class body in a token list with its resolved parent and interfaces.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 *
	 * @return list<array{fqn: string|null, extends: string|null, implements: list<string>, open: int, close: int}>
	 *   One entry per class, anonymous classes included with a null name.
	 */
	private function classes(array $tokens): array
	{
		$out = [];
		$namespace = '';
		$imports = [];
		$open = [];
		$count = count($tokens);
		for ($i = 0; $i < $count; $i++) {
			$token = $tokens[$i];
			if (!is_array($token)) {
				continue;
			}
			while ($open !== [] && $i > end($open)) {
				array_pop($open);
			}
			if ($token[0] === T_NAMESPACE) {
				$next = $this->nextNonSpace($tokens, $i);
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
			} elseif ($token[0] === T_USE && $open === []) {
				$this->readImport($tokens, $i, $imports);
			} elseif ($token[0] === T_CLASS) {
				$class = $this->readClass($tokens, $i, $namespace, $imports);
				if ($class !== null) {
					$out[] = $class;
					$open[] = $class['close'];
				}
			}
		}
		return $out;
	}

	/**
	 * Reads one class declaration that starts at a class keyword.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   Index of the class keyword.
	 * @param string $namespace
	 *   The current namespace.
	 * @param array<string, string> $imports
	 *   Imported names, keyed by lowercase alias.
	 *
	 * @return array{fqn: string|null, extends: string|null, implements: list<string>, open: int, close: int}|null
	 *   The class, or null for a `Name::class` constant or a header that does not parse.
	 */
	private function readClass(array $tokens, int $at, string $namespace, array $imports): ?array
	{
		$prev = $this->previousNonSpace($tokens, $at);
		if ($prev >= 0 && is_array($tokens[$prev]) && $tokens[$prev][0] === T_DOUBLE_COLON) {
			return null;
		}
		$next = $this->nextNonSpace($tokens, $at);
		if ($next === null) {
			return null;
		}
		$fqn = null;
		$cursor = $next;
		if (is_array($tokens[$next]) && $tokens[$next][0] === T_STRING) {
			$fqn = $namespace === '' ? $tokens[$next][1] : $namespace . '\\' . $tokens[$next][1];
			$cursor = $next + 1;
		} elseif ($tokens[$next] === '(') {
			$cursor = $this->matchingParen($tokens, $next) ?? $next;
		}

		$extends = null;
		$implements = [];
		$mode = null;
		$count = count($tokens);
		for ($k = $cursor; $k < $count; $k++) {
			$token = $tokens[$k];
			if ($token === '{') {
				$close = $this->matchingBrace($tokens, $k);
				return $close === null
					? null
					: [
						'fqn' => $fqn,
						'extends' => $extends,
						'implements' => $implements,
						'open' => $k,
						'close' => $close,
					];
			}
			if (!is_array($token)) {
				continue;
			}
			if ($token[0] === T_EXTENDS) {
				$mode = 'extends';
			} elseif ($token[0] === T_IMPLEMENTS) {
				$mode = 'implements';
			} elseif (in_array($token[0], self::NAME_TOKENS, true) && $mode !== null) {
				$name = $this->resolve($token, $namespace, $imports);
				if ($mode === 'extends') {
					$extends = $name;
				} else {
					$implements[] = $name;
				}
			}
		}
		return null;
	}

	/**
	 * Records the names one top-level `use` statement imports.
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
		$next = $this->nextNonSpace($tokens, $at);
		if ($next === null || $tokens[$next] === '(') {
			return;
		}
		if (is_array($tokens[$next]) && in_array($tokens[$next][0], [T_FUNCTION, T_CONST], true)) {
			return;
		}
		$text = '';
		for ($k = $next, $count = count($tokens); $k < $count && $tokens[$k] !== ';'; $k++) {
			$token = $tokens[$k];
			if (!is_array($token)) {
				$text .= $token;
			} elseif ($token[0] === T_AS) {
				$text .= ' as ';
			} elseif (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				$text .= $token[1];
			}
		}
		$prefix = '';
		$items = [$text];
		if (str_contains($text, '{')) {
			$prefix = rtrim(substr($text, 0, (int) strpos($text, '{')), '\\') . '\\';
			$items = explode(',', trim(substr($text, (int) strpos($text, '{') + 1), '}'));
		} elseif (str_contains($text, ',')) {
			$items = explode(',', $text);
		}
		foreach ($items as $item) {
			$parts = explode(' as ', trim($item));
			$name = $prefix . ltrim(trim($parts[0]), '\\');
			if ($name === $prefix) {
				continue;
			}
			$last = strrpos($name, '\\');
			$alias = isset($parts[1])
				? trim($parts[1])
				: ($last === false
					? $name
					: substr($name, $last + 1));
			$imports[strtolower($alias)] = $name;
		}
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
	 * Lists the instance methods declared directly in a class body.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{fqn: string|null, extends: string|null, implements: list<string>, open: int, close: int} $class
	 *   The class.
	 *
	 * @return list<array{name: string, line: int, open: int, declared: array{int, int}|null, close: int, arity: int, public: bool, static: bool, body: array{int, int}|null, typed: bool}>
	 *   Each method with the index of its parameter list's closing parenthesis, its parameter
	 *   count, and the indexes of its body braces. Static methods are left out.
	 */
	private function methods(array $tokens, array $class): array
	{
		$out = [];
		$depth = 0;
		for ($i = $class['open'] + 1; $i < $class['close']; $i++) {
			$token = $tokens[$i];
			if ($this->opens($token)) {
				$depth++;
			} elseif ($token === '}') {
				$depth--;
			} elseif ($depth === 0 && is_array($token) && $token[0] === T_FUNCTION) {
				$method = $this->readMethod($tokens, $i);
				if ($method !== null) {
					$out[] = $method;
				}
			}
		}
		return $out;
	}

	/**
	 * Reads one method that starts at a function keyword.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   Index of the function keyword.
	 *
	 * @return array{name: string, line: int, open: int, declared: array{int, int}|null, close: int, arity: int, public: bool, static: bool, body: array{int, int}|null, typed: bool}|null
	 *   The method, or null when the header does not parse.
	 */
	private function readMethod(array $tokens, int $at): ?array
	{
		$name = $this->nextNonSpace($tokens, $at);
		if ($name !== null && $tokens[$name] === '&') {
			$name = $this->nextNonSpace($tokens, $name);
		}
		if ($name === null || !is_array($tokens[$name]) || $tokens[$name][0] !== T_STRING) {
			return null;
		}
		$open = $this->nextNonSpace($tokens, $name);
		$close =
			$open === null || $tokens[$open] !== '(' ? null : $this->matchingParen($tokens, $open);
		if ($open === null || $close === null) {
			return null;
		}
		$arity = 0;
		$depth = 0;
		for ($k = $open + 1; $k < $close; $k++) {
			$token = $tokens[$k];
			if ($token === '(' || $token === '[') {
				$depth++;
			} elseif ($token === ')' || $token === ']') {
				$depth--;
			} elseif ($depth === 0 && is_array($token) && $token[0] === T_VARIABLE) {
				$arity++;
			}
		}

		$public = true;
		$static = false;
		for ($k = $at - 1; $k >= 0; $k--) {
			$token = $tokens[$k];
			if (!is_array($token)) {
				break;
			}
			if ($token[0] === T_STATIC) {
				$static = true;
			} elseif (in_array($token[0], [T_PRIVATE, T_PROTECTED], true)) {
				$public = false;
			} elseif (
				!in_array(
					$token[0],
					[T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_PUBLIC, T_ABSTRACT, T_FINAL],
					true,
				)
			) {
				break;
			}
		}
		$after = $this->nextNonSpace($tokens, $close);
		$declared = null;
		$brace = $after;
		if ($after !== null && $tokens[$after] === ':') {
			$brace = $after + 1;
			while ($brace < count($tokens) && $tokens[$brace] !== '{' && $tokens[$brace] !== ';') {
				$brace++;
			}
			$declared = [$after + 1, $brace];
		}
		$body = null;
		if ($brace !== null && ($tokens[$brace] ?? null) === '{') {
			$end = $this->matchingBrace($tokens, $brace);
			$body = $end === null ? null : [$brace, $end];
		}
		return [
			'name' => $tokens[$name][1],
			'line' => $tokens[$name][2],
			'open' => $open,
			'declared' => $declared,
			'close' => $close,
			'arity' => $arity,
			'public' => $public,
			'static' => $static,
			'body' => $body,
			'typed' => $after !== null && $tokens[$after] === ':',
		];
	}

	/**
	 * Finds the return type the class chain requires for a method name.
	 *
	 * @param array{fqn: string|null, extends: string|null, implements: list<string>, open: int, close: int} $class
	 *   The class.
	 * @param string $name
	 *   Lowercase method name.
	 * @param array<string, array{extends: string|null, implements: list<string>}> $known
	 *   Every class the rewriter has seen.
	 * @param string|null $why
	 *   Set to a refusal reason when the chain cannot be read, left null otherwise.
	 * @param bool $crossed
	 *   Set to true when a class of the module sits between the class and the class that
	 *   declares the type.
	 *
	 * @return string|null
	 *   The type to add, or null when none applies or the chain is unresolved.
	 */
	private function signature(
		array $class,
		string $name,
		array $known,
		?string &$why,
		bool &$crossed = false,
	): ?string {
		$typed = $this->typed;
		$interfaces = $class['implements'];
		$parent = $class['extends'];
		$seen = [];
		while ($parent !== null && !isset($seen[$parent])) {
			$seen[$parent] = true;
			if (isset($typed[$parent][$name])) {
				return $typed[$parent][$name];
			}
			$crossed = $crossed || isset($known[$parent]);
			$next = $known[$parent]['extends'] ?? ($this->parents[$parent] ?? null);
			foreach ($known[$parent]['implements'] ?? [] as $interface) {
				$interfaces[] = $interface;
			}
			if ($next === null && !isset($known[$parent]) && !isset($typed[$parent])) {
				$why = 'ancestor ' . $parent . ' is not in the module and not in the table';
				return null;
			}
			$parent = $next;
		}
		foreach ($interfaces as $interface) {
			foreach (self::INTERFACES as $owner => $methods) {
				if (strcasecmp($interface, $owner) === 0 && isset($methods[$name])) {
					return $methods[$name];
				}
			}
		}
		$php = array_change_key_case(self::INTERFACES);
		foreach ($interfaces as $interface) {
			if (!isset($php[strtolower($interface)])) {
				$why =
					'interface ' . $interface . ' is not readable, so the method may be required';
				return null;
			}
		}
		return null;
	}

	/**
	 * Checks whether a method can take the type, and names the reason when it cannot.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{name: string, line: int, open: int, declared: array{int, int}|null, close: int, arity: int, public: bool, static: bool, body: array{int, int}|null, typed: bool} $method
	 *   The method.
	 * @param string $name
	 *   Lowercase method name.
	 * @param string|null $type
	 *   The type the chain requires.
	 *
	 * @return string|null
	 *   A refusal reason, or null when the type can be added.
	 */
	private function refusal(array $tokens, array $method, string $name, ?string $type): ?string
	{
		if (!$method['public']) {
			return 'the method is not public, so it does not override the parent method';
		}
		if ($method['arity'] !== self::ARITY[$name]) {
			return sprintf(
				'takes %d parameters, the parent takes %d',
				$method['arity'],
				self::ARITY[$name],
			);
		}
		if ($type === null || $method['body'] === null) {
			return null;
		}
		return $this->bodyConflict($tokens, $method['body'], ltrim($type, '\\'));
	}

	/**
	 * Looks for a return in a method body that the type would reject.
	 *
	 * The check is conservative. It reads `return` statements outside nested functions and
	 * classes, and judges only a bare return, a literal, or a body that cannot return at all.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{int, int} $body
	 *   Indexes of the body braces.
	 * @param string $type
	 *   The type to add, without a leading backslash.
	 *
	 * @return string|null
	 *   A reason, or null when nothing in the body contradicts the type.
	 */
	private function bodyConflict(array $tokens, array $body, string $type): ?string
	{
		$returns = 0;
		$throws = false;
		$yields = false;
		for ($i = $body[0] + 1; $i < $body[1]; $i++) {
			$token = $tokens[$i];
			if (!is_array($token)) {
				continue;
			}
			if (in_array($token[0], [T_FUNCTION, T_CLASS], true)) {
				$i = $this->skipNested($tokens, $i, $body[1]);
			} elseif ($token[0] === T_YIELD || $token[0] === T_YIELD_FROM) {
				$yields = true;
				if (!in_array($type, ['mixed', 'Traversable'], true)) {
					return 'the body is a generator and the type is ' . $type;
				}
			} elseif ($token[0] === T_THROW) {
				$throws = true;
			} elseif ($token[0] === T_RETURN) {
				$returns++;
				$reason = $this->returnConflict($tokens, $i, $type);
				if ($reason !== null) {
					return $reason;
				}
			}
		}
		if ($returns === 0 && !$throws && !$yields && $type !== 'void') {
			return 'the body never returns a value and the type is ' . $type;
		}
		return null;
	}

	/**
	 * Judges one return statement against a type.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   Index of the return keyword.
	 * @param string $type
	 *   The type, without a leading backslash.
	 *
	 * @return string|null
	 *   A reason, or null when the statement is compatible or cannot be judged.
	 */
	private function returnConflict(array $tokens, int $at, string $type): ?string
	{
		$parts = [];
		$depth = 0;
		for ($k = $at + 1, $count = count($tokens); $k < $count; $k++) {
			$token = $tokens[$k];
			if ($token === ';' && $depth === 0) {
				break;
			}
			if ($token === '(' || $token === '[' || $this->opens($token)) {
				$depth++;
			} elseif ($token === ')' || $token === ']' || $token === '}') {
				$depth--;
			}
			if (
				!is_array($token) ||
				!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				$parts[] = $token;
			}
		}
		if ($type === 'void') {
			return $parts === [] ? null : 'a return carries a value and the type is void';
		}
		if ($parts === []) {
			return 'a bare return and the type is ' . $type;
		}
		$kind = $this->literalKind($parts);
		if ($kind === null || $type === 'mixed') {
			return null;
		}
		return $kind === $type
			? null
			: 'a return gives a ' . $kind . ' literal and the type is ' . $type;
	}

	/**
	 * Reads a method's declared return type and says whether it is wider than the parent's.
	 *
	 * Only parent types that the body check can prove are judged: array, bool, int and string.
	 * A declared type is wider when it is `mixed`, or a union (or a nullable type) that contains
	 * the parent's type. A type that is the same, narrower or unrelated is left alone.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{name: string, line: int, open: int, declared: array{int, int}|null, close: int, arity: int, public: bool, static: bool, body: array{int, int}|null, typed: bool} $method
	 *   The method.
	 * @param string $type
	 *   The parent's type from the table.
	 * @param string $name
	 *   Lowercase method name.
	 *
	 * @return string|null
	 *   The declared type as written, or null when it is not a supertype to narrow.
	 */
	private function widerThan(array $tokens, array $method, string $type, string $name): ?string
	{
		$parent = ltrim($type, '\\');
		if (
			!in_array($parent, self::CASTS, true) ||
			$method['declared'] === null ||
			!$method['public'] ||
			$method['arity'] !== self::ARITY[$name]
		) {
			return null;
		}
		$text = '';
		for ($k = $method['declared'][0]; $k < $method['declared'][1]; $k++) {
			$token = $tokens[$k];
			if (
				!is_array($token) ||
				!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				$text .= is_array($token) ? $token[1] : $token;
			}
		}
		if (str_contains($text, '(') || str_contains($text, ')') || str_contains($text, '&')) {
			return null;
		}
		$members = str_starts_with($text, '?') ? [substr($text, 1), 'null'] : explode('|', $text);
		$members = array_map(static fn(string $m): string => strtolower(ltrim($m, '\\')), $members);
		if ($members === ['mixed']) {
			return $text;
		}
		return count($members) > 1 && in_array($parent, $members, true) ? $text : null;
	}

	/**
	 * Builds the token replacements that turn a declared type into the parent's.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{int, int} $declared
	 *   Token range of the declared type, end exclusive.
	 * @param string $parent
	 *   The parent's type.
	 *
	 * @return array<int, string>
	 *   Replacement text by token index: the first type token becomes the parent's type and the
	 *   rest become empty. Whitespace and comments stay where they are.
	 */
	private function narrowing(array $tokens, array $declared, string $parent): array
	{
		$out = [];
		for ($k = $declared[0]; $k < $declared[1]; $k++) {
			$token = $tokens[$k];
			if (
				is_array($token) &&
				in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				continue;
			}
			$out[$k] = $out === [] ? $parent : '';
		}
		return $out;
	}

	/**
	 * Checks that narrowing a method's declared type cannot change what it returns.
	 *
	 * Every `return` must be provably of the parent's type, the body must end in a `return` or a
	 * `throw`, and the body must not be a generator.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{name: string, line: int, open: int, declared: array{int, int}|null, close: int, arity: int, public: bool, static: bool, body: array{int, int}|null, typed: bool} $method
	 *   The method.
	 * @param string $name
	 *   Lowercase method name.
	 * @param string $type
	 *   The parent's type, without a leading backslash.
	 * @param bool $parentCall
	 *   Whether `parent::<method>()` is known to return the parent's type: true when no class of
	 *   the module sits between this class and the table class.
	 *
	 * @return string|null
	 *   A reason, or null when the narrowing is safe.
	 */
	private function narrowConflict(
		array $tokens,
		array $method,
		string $name,
		string $type,
		bool $parentCall,
	): ?string {
		$body = $method['body'];
		if ($body === null) {
			return 'the method has no body to check';
		}
		$returns = [];
		for ($i = $body[0] + 1; $i < $body[1]; $i++) {
			$token = $tokens[$i];
			if (!is_array($token)) {
				continue;
			}
			if (in_array($token[0], [T_FUNCTION, T_CLASS], true)) {
				$i = $this->skipNested($tokens, $i, $body[1]);
			} elseif ($token[0] === T_YIELD || $token[0] === T_YIELD_FROM) {
				return 'the body is a generator';
			} elseif ($token[0] === T_RETURN) {
				$returns[] = $i;
			}
		}
		if ($returns === []) {
			return 'the body has no return statement';
		}
		if (!$this->endsInExit($tokens, $body)) {
			return 'the body can end without a return';
		}
		foreach ($returns as $at) {
			$parts = $this->returnParts($tokens, $at);
			if ($parts === []) {
				return 'a bare return on line ' . $tokens[$at][2];
			}
			if ($this->isProvable($parts, $type, $name, $parentCall)) {
				continue;
			}
			$first = $parts[0];
			$variable =
				count($parts) === 1 &&
				is_array($first) &&
				$first[0] === T_VARIABLE &&
				$first[1] !== '$this';
			$why = $variable
				? $this->variableConflict($tokens, $method, $first[1], $type, $name, $parentCall)
				: null;
			if ($variable && $why === null) {
				continue;
			}
			return sprintf(
				'the return on line %d is not shown to be %s%s',
				$tokens[$at][2],
				$type,
				$why === null ? '' : ': ' . $why,
			);
		}
		return null;
	}

	/**
	 * Checks that a method body ends in a statement that returns or throws.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{int, int} $body
	 *   Indexes of the body braces.
	 *
	 * @return bool
	 *   True when the last top-level statement starts with `return` or `throw`.
	 */
	private function endsInExit(array $tokens, array $body): bool
	{
		$depth = 0;
		$start = true;
		$last = null;
		for ($i = $body[0] + 1; $i < $body[1]; $i++) {
			$token = $tokens[$i];
			if (
				is_array($token) &&
				in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				continue;
			}
			if ($start) {
				$last = $i;
				$start = false;
			}
			if ($token === '(' || $token === '[' || $this->opens($token)) {
				$depth++;
			} elseif ($token === ')' || $token === ']' || $token === '}') {
				$depth--;
				$start = $token === '}' && $depth === 0;
			} elseif ($token === ';' && $depth === 0) {
				$start = true;
			}
		}
		$end = $this->previousNonSpace($tokens, $body[1]);
		return $last !== null &&
			$tokens[$end] === ';' &&
			is_array($tokens[$last]) &&
			in_array($tokens[$last][0], [T_RETURN, T_THROW], true);
	}

	/**
	 * Lists the tokens of a return statement's value, without whitespace and comments.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   Index of the return keyword.
	 *
	 * @return list<string|array{int, string, int}>
	 *   The tokens up to the statement's semicolon.
	 */
	private function returnParts(array $tokens, int $at): array
	{
		$parts = [];
		$depth = 0;
		for ($k = $at + 1, $count = count($tokens); $k < $count; $k++) {
			$token = $tokens[$k];
			if ($token === ';' && $depth === 0) {
				break;
			}
			if ($token === '(' || $token === '[' || $this->opens($token)) {
				$depth++;
			} elseif ($token === ')' || $token === ']' || $token === '}') {
				$depth--;
			}
			if (
				!is_array($token) ||
				!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				$parts[] = $token;
			}
		}
		return $parts;
	}

	/**
	 * Checks whether an expression is provably of a type from its tokens alone.
	 *
	 * Provable: an array literal, a literal of a scalar type, a cast to the type of a value with
	 * no operator in it, a call to a core function that always returns an array, and a call to the
	 * method's own parent version when that returns the type.
	 *
	 * @param list<string|array{int, string, int}> $parts
	 *   The expression's tokens.
	 * @param string $type
	 *   The type, without a leading backslash.
	 * @param string $name
	 *   Lowercase name of the method being checked.
	 * @param bool $parentCall
	 *   Whether the parent's version of the method returns the type.
	 *
	 * @return bool
	 *   True when the expression is of the type.
	 */
	private function isProvable(array $parts, string $type, string $name, bool $parentCall): bool
	{
		$first = $parts[0];
		$count = count($parts);
		if ($type === 'array' && ($first === '[' || (is_array($first) && $first[0] === T_ARRAY))) {
			$open = $first === '[' ? 0 : 1;
			return $open < $count && $this->closesAtEnd($parts, $open);
		}
		if (!is_array($first)) {
			return false;
		}
		if ($count === 1) {
			return $type !== 'array' && $this->literalKind($parts) === $type;
		}
		if (isset(self::CASTS[$first[0]])) {
			return self::CASTS[$first[0]] === $type && $this->isPrimary(array_slice($parts, 1));
		}
		if ($parentCall && $this->isParentCall($parts, $name)) {
			return true;
		}
		$call = $this->callName($parts);
		return $call !== null &&
			$type === 'array' &&
			in_array(strtolower(ltrim($call, '\\')), self::ARRAY_FUNCTIONS, true);
	}

	/**
	 * Names the function of an expression that is exactly one call, or null when it is not one.
	 *
	 * @param list<string|array{int, string, int}> $parts
	 *   The expression's tokens.
	 *
	 * @return string|null
	 *   The name as written, or null.
	 */
	private function callName(array $parts): ?string
	{
		$first = $parts[0];
		if (
			!is_array($first) ||
			!in_array($first[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) ||
			($parts[1] ?? null) !== '('
		) {
			return null;
		}
		return $this->closesAtEnd($parts, 1) ? $first[1] : null;
	}

	/**
	 * Checks whether an expression is a call to `parent::<method>(...)` and nothing more.
	 *
	 * @param list<string|array{int, string, int}> $parts
	 *   The expression's tokens.
	 * @param string $name
	 *   Lowercase method name.
	 *
	 * @return bool
	 *   True for the call.
	 */
	private function isParentCall(array $parts, string $name): bool
	{
		return count($parts) >= 5 &&
			is_array($parts[0]) &&
			$parts[0][0] === T_STRING &&
			strtolower($parts[0][1]) === 'parent' &&
			is_array($parts[1]) &&
			$parts[1][0] === T_DOUBLE_COLON &&
			is_array($parts[2]) &&
			$parts[2][0] === T_STRING &&
			strtolower($parts[2][1]) === $name &&
			$parts[3] === '(' &&
			$this->closesAtEnd($parts, 3);
	}

	/**
	 * Checks that the bracket at an index closes at the last token.
	 *
	 * @param list<string|array{int, string, int}> $parts
	 *   The expression's tokens.
	 * @param int $from
	 *   Index of the opening bracket.
	 *
	 * @return bool
	 *   True when it closes at the end and nothing follows it.
	 */
	private function closesAtEnd(array $parts, int $from): bool
	{
		$depth = 0;
		$last = count($parts) - 1;
		for ($k = $from; $k <= $last; $k++) {
			$token = $parts[$k];
			if ($token === '(' || $token === '[' || $this->opens($token)) {
				$depth++;
			} elseif ($token === ')' || $token === ']' || $token === '}') {
				$depth--;
				if ($depth === 0) {
					return $k === $last;
				}
			}
		}
		return false;
	}

	/**
	 * Checks that an expression holds no operator outside brackets, so a cast binds all of it.
	 *
	 * @param list<string|array{int, string, int}> $parts
	 *   The expression's tokens.
	 *
	 * @return bool
	 *   True for names, variables, literals, member access and bracketed groups.
	 */
	private function isPrimary(array $parts): bool
	{
		$allowed = [
			T_VARIABLE,
			T_STRING,
			T_NAME_QUALIFIED,
			T_NAME_FULLY_QUALIFIED,
			T_OBJECT_OPERATOR,
			T_NULLSAFE_OBJECT_OPERATOR,
			T_DOUBLE_COLON,
			T_LNUMBER,
			T_DNUMBER,
			T_CONSTANT_ENCAPSED_STRING,
		];
		$depth = 0;
		foreach ($parts as $token) {
			if ($token === '(' || $token === '[' || $this->opens($token)) {
				$depth++;
			} elseif ($token === ')' || $token === ']' || $token === '}') {
				$depth--;
			} elseif ($depth === 0 && (!is_array($token) || !in_array($token[0], $allowed, true))) {
				return false;
			}
		}
		return $parts !== [] && $depth === 0;
	}

	/**
	 * Judges a returned variable: every use of it in the method must keep it of the type.
	 *
	 * Allowed uses are an assignment of a provable value at the start of a statement, an element
	 * access on an array, the returned value itself, and `isset`, `empty`, `count` and `is_array`.
	 * Anything else, including a parameter of the same name, might change the variable.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{name: string, line: int, open: int, declared: array{int, int}|null, close: int, arity: int, public: bool, static: bool, body: array{int, int}|null, typed: bool} $method
	 *   The method.
	 * @param string $variable
	 *   The variable, with its dollar sign.
	 * @param string $type
	 *   The parent's type.
	 * @param string $name
	 *   Lowercase method name.
	 * @param bool $parentCall
	 *   Whether the parent's version of the method returns the type.
	 *
	 * @return string|null
	 *   A reason, or null when the variable is provably of the type.
	 */
	private function variableConflict(
		array $tokens,
		array $method,
		string $variable,
		string $type,
		string $name,
		bool $parentCall,
	): ?string {
		$body = $method['body'] ?? [0, 0];
		for ($k = $method['open'] + 1; $k < $method['close']; $k++) {
			if (
				is_array($tokens[$k]) &&
				$tokens[$k][0] === T_VARIABLE &&
				$tokens[$k][1] === $variable
			) {
				return $variable . ' is a parameter';
			}
		}
		$assigned = 0;
		$reads = ['isset' => T_ISSET, 'empty' => T_EMPTY];
		$calls = ['count', 'is_array'];
		for ($i = $body[0] + 1; $i < $body[1]; $i++) {
			$token = $tokens[$i];
			if (!is_array($token) || $token[0] !== T_VARIABLE || $token[1] !== $variable) {
				continue;
			}
			$prev = $this->previousNonSpace($tokens, $i);
			$next = $this->nextNonSpace($tokens, $i);
			$after = $next === null ? null : $tokens[$next];
			$before = $prev < 0 ? null : $tokens[$prev];
			if ($after === '[' && $type === 'array') {
				continue;
			}
			if (is_array($before) && $before[0] === T_RETURN && $after === ';') {
				continue;
			}
			if ($before === '(' && $after === ')') {
				$caller = $this->previousNonSpace($tokens, $prev);
				$word = $caller < 0 ? null : $tokens[$caller];
				if (
					is_array($word) &&
					(in_array($word[0], $reads, true) ||
						($word[0] === T_STRING && in_array(strtolower($word[1]), $calls, true)))
				) {
					continue;
				}
			}
			if ($after === '=' && in_array($before, [';', '{', '}'], true)) {
				$parts = $this->returnParts($tokens, $next);
				if ($parts !== [] && $this->isProvable($parts, $type, $name, $parentCall)) {
					$assigned++;
					continue;
				}
				return $variable . ' is assigned a value not shown to be ' . $type;
			}
			return $variable . ' is used in a way the check cannot follow';
		}
		return $assigned > 0 ? null : $variable . ' is never assigned in the method';
	}

	/**
	 * Names the type of a single literal expression.
	 *
	 * @param list<string|array{int, string, int}> $parts
	 *   The expression's tokens without whitespace.
	 *
	 * @return string|null
	 *   The literal's type, or null when the expression is not one literal.
	 */
	private function literalKind(array $parts): ?string
	{
		if (count($parts) === 1 && is_array($parts[0])) {
			$token = $parts[0];
			return match (true) {
				$token[0] === T_LNUMBER => 'int',
				$token[0] === T_DNUMBER => 'float',
				$token[0] === T_CONSTANT_ENCAPSED_STRING => 'string',
				$token[0] === T_STRING && strtolower($token[1]) === 'null' => 'null',
				$token[0] === T_STRING && in_array(strtolower($token[1]), ['true', 'false'], true)
					=> 'bool',
				default => null,
			};
		}
		$first = $parts[0];
		$last = $parts[count($parts) - 1];
		$short = $first === '[' && $last === ']';
		$long = is_array($first) && $first[0] === T_ARRAY && $last === ')';
		return $short || $long ? 'array' : null;
	}

	/**
	 * Skips a nested function, closure or class and returns the index of its closing brace.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   Index of the function or class keyword.
	 * @param int $limit
	 *   Index the search stops before.
	 *
	 * @return int
	 *   Index to continue from.
	 */
	private function skipNested(array $tokens, int $at, int $limit): int
	{
		for ($k = $at + 1; $k < $limit; $k++) {
			if ($tokens[$k] === '{') {
				return $this->matchingBrace($tokens, $k) ?? $limit;
			}
			if ($tokens[$k] === ';') {
				return $k;
			}
		}
		return $limit;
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
	private function matchingBrace(array $tokens, int $open): ?int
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
	 * Finds the parenthesis that closes the one at an index.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the opening parenthesis.
	 *
	 * @return int|null
	 *   Index of the matching closing parenthesis, or null when they never balance.
	 */
	private function matchingParen(array $tokens, int $open): ?int
	{
		$depth = 0;
		for ($k = $open, $count = count($tokens); $k < $count; $k++) {
			if ($tokens[$k] === '(') {
				$depth++;
			} elseif ($tokens[$k] === ')') {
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
	private function nextNonSpace(array $tokens, int $index): ?int
	{
		for ($k = $index + 1, $count = count($tokens); $k < $count; $k++) {
			if (
				!is_array($tokens[$k]) ||
				!in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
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
	private function previousNonSpace(array $tokens, int $index): int
	{
		for ($k = $index - 1; $k >= 0; $k--) {
			if (
				!is_array($tokens[$k]) ||
				!in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				return $k;
			}
		}
		return -1;
	}
}

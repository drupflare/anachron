<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Php;

/**
 * Rewrites the curly string offset syntax PHP 8.0 removed ($str{0}) to square brackets.
 *
 * It also renames a global `__autoload()`, which PHP 8 will not compile, and registers it, and
 * parenthesizes a ternary chain the way PHP 7 grouped it.
 * Each replacement stays on its own line, so the output keeps the input's line count and every
 * line number in a stack trace. A `DeprecationRewriter` passed to the constructor runs on the
 * output, so the result compiles on PHP 8.3 to 8.5 without a deprecation message.
 */
final class SyntaxRewriter
{
	/**
	 * Comparisons whose answer PHP 8 changed for a string that is not numeric.
	 */
	private const COMPARISONS = [
		'<',
		'>',
		T_IS_SMALLER_OR_EQUAL,
		T_IS_GREATER_OR_EQUAL,
		T_IS_EQUAL,
		T_IS_NOT_EQUAL,
		T_SPACESHIP,
	];

	/**
	 * Tokens that bind looser than a comparison, before its left operand or after its right one.
	 */
	private const LOOSER = [
		',',
		';',
		'{',
		'}',
		'?',
		':',
		T_DOUBLE_ARROW,
		T_BOOLEAN_AND,
		T_BOOLEAN_OR,
		T_LOGICAL_AND,
		T_LOGICAL_OR,
		T_LOGICAL_XOR,
	];

	/**
	 * Keywords that can stand as a name in an operand.
	 */
	private const OPERAND_NAMES = [
		T_STRING,
		T_VARIABLE,
		T_STATIC,
		T_NAME_QUALIFIED,
		T_NAME_FULLY_QUALIFIED,
		T_NAME_RELATIVE,
		T_ARRAY,
		T_ISSET,
		T_EMPTY,
	];

	/**
	 * Keywords after which a new expression starts.
	 */
	private const EXPRESSION_STARTS = [
		T_RETURN,
		T_ECHO,
		T_PRINT,
		T_CASE,
		T_YIELD,
		T_THROW,
		T_LOGICAL_AND,
		T_LOGICAL_OR,
		T_LOGICAL_XOR,
	];

	/**
	 * Assignments and the array arrow, which bind looser than a ternary.
	 */
	private const ASSIGNMENTS = [
		'=',
		T_DOUBLE_ARROW,
		T_PLUS_EQUAL,
		T_MINUS_EQUAL,
		T_MUL_EQUAL,
		T_DIV_EQUAL,
		T_CONCAT_EQUAL,
		T_MOD_EQUAL,
		T_AND_EQUAL,
		T_OR_EQUAL,
		T_XOR_EQUAL,
		T_SL_EQUAL,
		T_SR_EQUAL,
		T_POW_EQUAL,
		T_COALESCE_EQUAL,
	];

	/**
	 * Constructs a rewriter.
	 *
	 * @param string|null $requestTime
	 *   An expression that answers the current request time. When set, every use of the
	 *   REQUEST_TIME constant becomes that expression, and every use of NODE_NEW_LIMIT becomes
	 *   `\anachron_node_new_limit()`, because a constant freezes at the first request in a process
	 *   that serves many. Null leaves both constants alone.
	 * @param array<int, string> $untypedParameters
	 *   Parameter names, without the dollar sign, whose `array` type is dropped. Code written
	 *   for an array that a host now passes as an object, one that reads like an array, fails
	 *   on the type alone. A method's parameter with one of these names also loses its
	 *   reference marker, because a parent method that takes the value rejects a reference.
	 * @param DeprecationRewriter|null $deprecations
	 *   A rewriter to run on the output of the other rewrites. Null skips it.
	 * @param array<int, string> $legacyCalls
	 *   More function names, lowercase, whose calls go to their `legacy_` helper.
	 * @param bool $numericComparisons
	 *   Whether a comparison of a value with a number literal, or with a string literal that is not
	 *   numeric, answers as PHP 7 did, where such a string counted as a number. For code written to
	 *   run on PHP 7 or older.
	 */
	public function __construct(
		private readonly ?string $requestTime = null,
		private readonly array $untypedParameters = [],
		private readonly ?DeprecationRewriter $deprecations = null,
		private readonly array $legacyCalls = [],
		private readonly bool $numericComparisons = false,
	) {}

	/**
	 * Rewrites every curly offset, and the request time constant when configured, in a source.
	 *
	 * @param string $code
	 *   PHP source.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives each use of the constant that cannot become an expression, because PHP
	 *   evaluates its position at compile time, and each form `DeprecationRewriter` refuses.
	 *   Those uses stay as written.
	 *
	 * @return string
	 *   The rewritten source, or the same string when there is nothing to rewrite.
	 */
	public function rewrite(string $code, array &$refused = []): string
	{
		$tokens = token_get_all($code);
		$replace =
			$this->requestTimeSites($tokens, $refused) +
			$this->createFunctionSites($tokens, $refused) +
			$this->untypedSites($tokens) +
			$this->legacyCallSites($tokens) +
			$this->formStateReferenceSites($tokens) +
			$this->translatedKeySites($tokens);
		[$before, $after] = $this->positionalSites($tokens);
		$replace += $this->autoloadSites($tokens, $after);
		$this->ternarySites($tokens, $before, $after);
		if ($this->numericComparisons) {
			$this->comparisonSites($tokens, $before, $after);
		}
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
		$out = $code;
		if ($replace !== [] || $before !== [] || $after !== []) {
			$out = '';
			foreach ($tokens as $index => $token) {
				$out .=
					($before[$index] ?? '') .
					($replace[$index] ?? (is_array($token) ? $token[1] : $token)) .
					($after[$index] ?? '');
			}
		}

		if ($this->deprecations === null) {
			return $out;
		}
		$deprecations = [];
		$out = $this->deprecations->rewrite($out, $deprecations);
		array_push($refused, ...$deprecations);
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
		$defaults = [];
		$awaitBody = null;
		$pending = null;
		$const = false;
		foreach ($tokens as $index => $token) {
			if (!is_array($token)) {
				if ($token === '(') {
					$parens[] = $this->opensParameters($tokens, $index) ? $index : null;
				} elseif ($token === ')') {
					$closed = array_pop($parens);
					if ($closed !== null && isset($defaults[$closed])) {
						$awaitBody = $defaults[$closed];
						unset($defaults[$closed]);
					}
				} elseif ($token === '{') {
					$braces[] = $pending ?? 'other';
					$pending = null;
					if ($awaitBody !== null) {
						$inserts = '';
						foreach ($awaitBody as $default) {
							$replace[$default['token']] = 'null';
							$inserts .=
								" if ({$default['name']} === null) { " .
								"{$default['name']} = {$default['expression']}; }";
						}
						$replace[$index] = '{' . $inserts;
						$awaitBody = null;
					}
				} elseif ($token === '}') {
					array_pop($braces);
				} elseif ($token === ';') {
					foreach ($awaitBody ?? [] as $default) {
						$refused[] = [
							'line' => $default['line'],
							'reason' => 'a parameter default',
						];
					}
					$awaitBody = null;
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
			} elseif (($constant = $this->timeConstantAt($tokens, $index)) !== null) {
				$expression =
					$constant === 'NODE_NEW_LIMIT'
						? '\anachron_node_new_limit()'
						: $this->requestTime;
				$open = $this->innermostParameters($parens);
				$name =
					$const || $open === null ? null : $this->directDefault($tokens, $index, $open);
				if ($name !== null) {
					$defaults[$open][] = [
						'token' => $index,
						'name' => $name,
						'line' => $token[2],
						'expression' => $expression,
					];
					continue;
				}
				$reason = match (true) {
					$const => 'a constant declaration',
					$open !== null => 'a parameter default',
					end($braces) === 'class' => 'a class body outside a method',
					default => null,
				};
				if ($reason === null) {
					$replace[$index] = $expression;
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
		$methods = $this->methodParameterLists($tokens);
		$names = array_map(
			static fn(string $name): string => '$' . $name,
			$this->untypedParameters,
		);
		$replace = [];
		$parens = [];
		foreach ($tokens as $index => $token) {
			if ($token === '(') {
				$parens[] = $this->opensParameters($tokens, $index) ? $index : null;
			} elseif ($token === ')') {
				array_pop($parens);
			} elseif (
				is_array($token) &&
				$token[0] === T_VARIABLE &&
				in_array($token[1], $names, true) &&
				is_int(end($parens))
			) {
				$type = $this->typeBefore($tokens, $index);
				$amp = $this->referenceMarker($tokens, $index);
				if ($amp !== null && isset($methods[end($parens)])) {
					$replace[$amp] = '';
				}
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
	 * Finds the parameter lists of the methods declared in a class body.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 *
	 * @return array<int, true>
	 *   Index of each parenthesis that opens a method's parameter list.
	 */
	private function methodParameterLists(array $tokens): array
	{
		$lists = [];
		$bodies = [];
		$classHead = false;
		$inClass = false;
		foreach ($tokens as $index => $token) {
			if ($token === '{') {
				$bodies[] = $classHead;
				$classHead = false;
			} elseif ($token === '}') {
				array_pop($bodies);
			} elseif ($token === ';') {
				$classHead = false;
			} elseif (
				is_array($token) &&
				in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)
			) {
				$bodies[] = false;
			} elseif (
				is_array($token) &&
				in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)
			) {
				$prev = $this->previousNonSpace($tokens, $index);
				$classHead =
					$prev < 0 || !is_array($tokens[$prev]) || $tokens[$prev][0] !== T_DOUBLE_COLON;
			} elseif (is_array($token) && in_array($token[0], [T_FUNCTION, T_FN], true)) {
				$inClass = $token[0] === T_FUNCTION && end($bodies) === true;
			} elseif ($token === '(' && $inClass && $this->opensParameters($tokens, $index)) {
				$lists[$index] = true;
			}
		}
		return $lists;
	}

	/**
	 * Wraps the value compared with a number literal in legacy_number().
	 *
	 * Only a variable, a member chain or a call that is the whole of its operand is wrapped. A call
	 * is never a constant expression, so no declaration gains one.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array<int, string> $before
	 *   Text to write before a token.
	 * @param array<int, string> $after
	 *   Text to write after a token.
	 */
	private function comparisonSites(array $tokens, array &$before, array &$after): void
	{
		foreach ($tokens as $index => $token) {
			if (!in_array(is_array($token) ? $token[0] : $token, self::COMPARISONS, true)) {
				continue;
			}
			$left = $this->previousCode($tokens, $index);
			$right = $this->nextCode($tokens, $index);
			if ($left < 0 || $right < 0) {
				continue;
			}
			if ($this->stringAgainstValue($tokens, $index, $left, $right, $before, $after)) {
				continue;
			}
			$literalEnd = $tokens[$right] === '-' ? $this->nextCode($tokens, $right) : $right;
			if ($this->isNumber($tokens, $literalEnd)) {
				$start = $this->operandStart($tokens, $left);
				if ($start !== null && $this->bounds($tokens, $start, $literalEnd)) {
					$before[$start] = ($before[$start] ?? '') . 'legacy_number(';
					$after[$left] = ($after[$left] ?? '') . ')';
				}
				continue;
			}
			if (!$this->isNumber($tokens, $left)) {
				continue;
			}
			$literal = $this->previousCode($tokens, $left);
			$literal = $literal >= 0 && $tokens[$literal] === '-' ? $literal : $left;
			$end = $this->operandEnd($tokens, $right);
			if ($end !== null && $this->bounds($tokens, $literal, $end)) {
				$before[$right] = ($before[$right] ?? '') . 'legacy_number(';
				$after[$end] = ($after[$end] ?? '') . ')';
			}
		}
	}

	/**
	 * Wraps the value that `==` or `!=` compares with a string that is not numeric.
	 *
	 * PHP 7 found the number 0 equal to such a string. legacy_like() answers the string itself for
	 * that number, so the comparison comes out as it did.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   The operator.
	 * @param int $left
	 *   The token before it.
	 * @param int $right
	 *   The token after it.
	 * @param array<int, string> $before
	 *   Text to write before a token.
	 * @param array<int, string> $after
	 *   Text to write after a token.
	 *
	 * @return bool
	 *   True when one side is such a string, whether or not the other could be wrapped.
	 */
	private function stringAgainstValue(
		array $tokens,
		int $index,
		int $left,
		int $right,
		array &$before,
		array &$after,
	): bool {
		$string = null;
		if ($this->isText($tokens, $right)) {
			$string = $right;
			$end = $left;
			$start = $this->operandStart($tokens, $left);
		} elseif ($this->isText($tokens, $left)) {
			$string = $left;
			$start = $right;
			$end = $this->operandEnd($tokens, $right);
		}
		if ($string === null) {
			return false;
		}
		$kind = $this->kindOf($tokens[$index]);
		if (
			($kind === T_IS_EQUAL || $kind === T_IS_NOT_EQUAL) &&
			$start !== null &&
			$end !== null &&
			$this->bounds($tokens, min($start, $string), max($end, $string))
		) {
			$before[$start] = ($before[$start] ?? '') . 'legacy_like(';
			$after[$end] = ($after[$end] ?? '') . ', ' . $tokens[$string][1] . ')';
		}
		return true;
	}

	/**
	 * Checks whether the token at an index is a string literal that is not numeric.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   The index.
	 */
	private function isText(array $tokens, int $at): bool
	{
		return $this->kindOf($tokens[$at]) === T_CONSTANT_ENCAPSED_STRING &&
			!is_numeric(substr($tokens[$at][1], 1, -1));
	}

	/**
	 * Checks that a comparison from one token to another is not part of a tighter operation.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $first
	 *   The first token of the left operand.
	 * @param int $last
	 *   The last token of the right operand.
	 */
	private function bounds(array $tokens, int $first, int $last): bool
	{
		$prev = $this->previousCode($tokens, $first);
		$next = $this->nextCode($tokens, $last);
		$opens = [
			'(',
			'[',
			'=',
			T_OPEN_TAG,
			T_RETURN,
			T_ECHO,
			...self::LOOSER,
			...self::ASSIGNMENTS,
		];
		$closes = [')', ']', T_CLOSE_TAG, ...self::LOOSER];

		return ($prev < 0 || in_array($this->kindOf($tokens[$prev]), $opens, true)) &&
			($next < 0 || in_array($this->kindOf($tokens[$next]), $closes, true));
	}

	/**
	 * Finds where the variable, chain or call that ends at a token starts.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   The operand's last token.
	 *
	 * @return int|null
	 *   Its first token, or null when it is none of those or could be a constant.
	 */
	private function operandStart(array $tokens, int $at): ?int
	{
		$varies = false;
		while (true) {
			$token = $tokens[$at];
			if ($token === ')' || $token === ']') {
				$open = $this->opener($tokens, $at);
				if ($open === null) {
					return null;
				}
				$prev = $this->previousCode($tokens, $open);
				$kind = $prev < 0 ? null : $this->kindOf($tokens[$prev]);
				if (!in_array($kind, self::OPERAND_NAMES, true) && $kind !== ')' && $kind !== ']') {
					return $varies ? $open : null;
				}
				$varies = $varies || $token === ')';
				$at = $prev;
				continue;
			}
			if (!in_array($this->kindOf($token), self::OPERAND_NAMES, true)) {
				return null;
			}
			$varies = $varies || $this->kindOf($token) === T_VARIABLE;
			$prev = $this->previousCode($tokens, $at);
			if ($prev < 0 || !$this->joins($tokens[$prev])) {
				return $varies ? $at : null;
			}
			$at = $this->previousCode($tokens, $prev);
			if ($at < 0) {
				return null;
			}
		}
	}

	/**
	 * Finds where the variable, chain or call that starts at a token ends.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   The operand's first token.
	 */
	private function operandEnd(array $tokens, int $at): ?int
	{
		if (!in_array($this->kindOf($tokens[$at]), self::OPERAND_NAMES, true)) {
			return null;
		}
		$varies = $this->kindOf($tokens[$at]) === T_VARIABLE;
		while (true) {
			$next = $this->nextCode($tokens, $at);
			if ($next >= 0 && ($tokens[$next] === '(' || $tokens[$next] === '[')) {
				$close = $this->closer($tokens, $next);
				if ($close === null) {
					return null;
				}
				$varies = $varies || $tokens[$next] === '(';
				$at = $close;
			} elseif ($next >= 0 && $this->joins($tokens[$next])) {
				$at = $this->nextCode($tokens, $next);
				if ($at < 0 || !in_array($this->kindOf($tokens[$at]), self::OPERAND_NAMES, true)) {
					return null;
				}
				$varies = $varies || $this->kindOf($tokens[$at]) === T_VARIABLE;
			} else {
				return $varies ? $at : null;
			}
		}
	}

	/**
	 * Gives the token that opens the group a `)` or `]` closes.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $close
	 *   Index of the closing token.
	 */
	private function opener(array $tokens, int $close): ?int
	{
		[$open, $shut] = $tokens[$close] === ')' ? ['(', ')'] : ['[', ']'];
		$depth = 0;
		for ($at = $close; $at >= 0; $at--) {
			if ($tokens[$at] === $shut) {
				$depth++;
			} elseif ($tokens[$at] === $open && --$depth === 0) {
				return $at;
			}
		}
		return null;
	}

	/**
	 * Gives the token that closes the group a `(` or `[` opens.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the opening token.
	 */
	private function closer(array $tokens, int $open): ?int
	{
		[$up, $down] = $tokens[$open] === '(' ? ['(', ')'] : ['[', ']'];
		$depth = 0;
		for ($at = $open, $count = count($tokens); $at < $count; $at++) {
			if ($tokens[$at] === $up) {
				$depth++;
			} elseif ($tokens[$at] === $down && --$depth === 0) {
				return $at;
			}
		}
		return null;
	}

	/**
	 * Checks whether a token joins two parts of a member chain.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 */
	private function joins(string|array $token): bool
	{
		return in_array(
			$this->kindOf($token),
			[T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON],
			true,
		);
	}

	/**
	 * Checks whether the token at an index is a number literal.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   The index, or -1.
	 */
	private function isNumber(array $tokens, int $at): bool
	{
		return $at >= 0 && in_array($this->kindOf($tokens[$at]), [T_LNUMBER, T_DNUMBER], true);
	}

	/**
	 * Gives a token's kind, or its character for a one-character token.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 */
	private function kindOf(string|array $token): int|string
	{
		return is_array($token) ? $token[0] : $token;
	}

	/**
	 * The index of the token before one, skipping whitespace and comments, or -1.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   The index to look before.
	 */
	private function previousCode(array $tokens, int $at): int
	{
		for ($at--; $at >= 0; $at--) {
			if (
				!in_array(
					$this->kindOf($tokens[$at]),
					[T_WHITESPACE, T_COMMENT, T_DOC_COMMENT],
					true,
				)
			) {
				return $at;
			}
		}
		return -1;
	}

	/**
	 * The index of the token after one, skipping whitespace and comments, or -1.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   The index to look after.
	 */
	private function nextCode(array $tokens, int $at): int
	{
		for ($at++, $count = count($tokens); $at < $count; $at++) {
			if (
				!in_array(
					$this->kindOf($tokens[$at]),
					[T_WHITESPACE, T_COMMENT, T_DOC_COMMENT],
					true,
				)
			) {
				return $at;
			}
		}
		return -1;
	}

	/**
	 * Parenthesizes `a ? b : c ? d : e` as `(a ? b : c) ? d : e`, the grouping PHP 7 gave it.
	 *
	 * PHP 8 refuses the form without parentheses. A chain of `?:` alone is still allowed and stays.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array<int, string> $before
	 *   Text to write before a token, which gains the opening parentheses.
	 * @param array<int, string> $after
	 *   Text to write after a token, which gains the closing ones.
	 */
	private function ternarySites(array $tokens, array &$before, array &$after): void
	{
		// per bracket level: where the expression starts, the ternaries still waiting for their
		// colon (true for `?:`), the kind of the last finished one, and whether a block opened it
		$fresh = ['start' => null, 'open' => [], 'done' => null, 'block' => false];
		$frame = $fresh;
		$stack = [];
		$last = -1;
		foreach ($tokens as $index => $token) {
			$kind = is_array($token) ? $token[0] : $token;
			if (in_array($kind, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				continue;
			}
			if (
				in_array($kind, [';', ',', T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML], true) ||
				in_array($kind, self::EXPRESSION_STARTS, true) ||
				($frame['open'] === [] && in_array($kind, self::ASSIGNMENTS, true))
			) {
				$frame = ['block' => $frame['block']] + $fresh;
				$last = $index;
				continue;
			}
			if (in_array($kind, [')', ']', '}'], true)) {
				$block = $frame['block'];
				$frame = array_pop($stack) ?? $fresh;
				if ($block) {
					$frame = ['block' => $frame['block']] + $fresh;
				}
				$last = $index;
				continue;
			}
			$frame['start'] ??= $index;
			if (in_array($kind, ['(', '[', T_ATTRIBUTE], true) || $this->opens($token)) {
				$stack[] = $frame;
				$frame = ['block' => $kind === '{'] + $fresh;
			} elseif ($kind === '?' && !$this->precedesType($tokens, $last)) {
				$next = $this->nextNonSpace($tokens, $index);
				$short = $next >= 0 && $tokens[$next] === ':';
				if (
					$frame['open'] === [] &&
					$frame['done'] !== null &&
					!($short && $frame['done'])
				) {
					$before[$frame['start']] = ($before[$frame['start']] ?? '') . '(';
					$after[$last] = ($after[$last] ?? '') . ')';
				}
				$frame['open'][] = $short;
			} elseif ($kind === ':') {
				if ($frame['open'] === []) {
					$frame = ['block' => $frame['block']] + $fresh;
				} else {
					$frame['done'] = array_pop($frame['open']);
				}
			}
			$last = $index;
		}
	}

	/**
	 * Checks whether a `?` after this token marks a nullable type, not a ternary.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $last
	 *   Index of the significant token before the `?`, or -1.
	 */
	private function precedesType(array $tokens, int $last): bool
	{
		if ($last < 0) {
			return true;
		}
		$token = $tokens[$last];

		return is_array($token)
			? in_array(
				$token[0],
				[T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_READONLY, T_VAR],
				true,
			)
			: in_array($token, ['(', ',', ':', '|'], true);
	}

	/**
	 * Renames a global `__autoload()` and its calls, and registers it where it was declared.
	 *
	 * PHP 8 stops at the declaration, even inside a branch that never runs. A file with a
	 * namespace is left alone, as is a method of that name.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array<int, string> $after
	 *   Text to write after a token, which gains the registration.
	 *
	 * @return array<int, string>
	 *   Replacements by token index.
	 */
	private function autoloadSites(array $tokens, array &$after): array
	{
		$replace = [];
		$methods = null;
		foreach ($tokens as $index => $token) {
			if ($this->isToken($token, T_NAMESPACE)) {
				return [];
			}
			if (!$this->isToken($token, T_STRING) || strtolower($token[1]) !== '__autoload') {
				continue;
			}
			$prev = $this->previousNonSpace($tokens, $index);
			if ($prev >= 0 && $this->isReferenceOrSpread($tokens[$prev])) {
				$prev = $this->previousNonSpace($tokens, $prev);
			}
			$open = $this->nextNonSpace($tokens, $index);
			if ($open < 0 || $tokens[$open] !== '(') {
				continue;
			}
			if ($prev < 0 || !$this->isToken($tokens[$prev], T_FUNCTION)) {
				if ($this->isCallName($tokens, $index)) {
					$replace[$index] = 'legacy_autoload';
				}
				continue;
			}
			$methods ??= $this->methodParameterLists($tokens);
			if (isset($methods[$open])) {
				continue;
			}
			$brace = array_search('{', array_slice($tokens, $open, null, true), true);
			$close = $brace === false ? null : $this->closingBrace($tokens, $brace);
			if ($close === null) {
				continue;
			}
			$replace[$index] = 'legacy_autoload';
			$after[$close] =
				($after[$close] ?? '') . " \\spl_autoload_register('legacy_autoload');";
		}
		return $replace;
	}

	/**
	 * Finds the reference marker of the parameter whose variable sits at an index.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $variable
	 *   Index of the variable.
	 *
	 * @return int|null
	 *   Index of the ampersand directly before the variable, or null when the parameter is not
	 *   by reference, is variadic, or is a promoted property (a visibility keyword or `readonly`
	 *   sits in its declaration).
	 */
	private function referenceMarker(array $tokens, int $variable): ?int
	{
		$amp = $this->previousNonSpace($tokens, $variable);
		if (
			$amp < 0 ||
			!$this->isReferenceOrSpread($tokens[$amp]) ||
			(is_array($tokens[$amp]) && $tokens[$amp][0] === T_ELLIPSIS)
		) {
			return null;
		}
		for ($k = $amp - 1; $k >= 0 && !in_array($tokens[$k], ['(', ','], true); $k--) {
			if (
				is_array($tokens[$k]) &&
				in_array($tokens[$k][0], [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY], true)
			) {
				return null;
			}
		}
		return $amp;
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
	 * Finds the innermost parameter list the tokens sit in.
	 *
	 * @param array<int, int|null> $parens
	 *   The open parentheses, each the index of a parameter list or null for another one.
	 *
	 * @return int|null
	 *   The index of the innermost parameter list's parenthesis, or null outside one.
	 */
	private function innermostParameters(array $parens): ?int
	{
		for ($k = count($parens) - 1; $k >= 0; $k--) {
			if ($parens[$k] !== null) {
				return $parens[$k];
			}
		}
		return null;
	}

	/**
	 * Returns the variable of an untyped parameter whose whole default is the token at an index.
	 *
	 * Only `$x = REQUEST_TIME` followed by a comma or the closing parenthesis qualifies. An arrow
	 * function has no body to hold the assignment, so its defaults are not rewritten.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of the request time constant.
	 * @param int $open
	 *   Index of the parameter list's parenthesis.
	 *
	 * @return string|null
	 *   The variable name, such as `$t`, or null when the default is not rewritable.
	 */
	private function directDefault(array $tokens, int $index, int $open): ?string
	{
		$arrow = $this->previousNonSpace($tokens, $open);
		if ($arrow >= 0 && is_array($tokens[$arrow]) && $tokens[$arrow][0] === T_FN) {
			return null;
		}
		$equals = $this->previousNonSpace($tokens, $index);
		if ($equals < 0 || $tokens[$equals] !== '=') {
			return null;
		}
		$variable = $this->previousNonSpace($tokens, $equals);
		if (
			$variable < 0 ||
			!is_array($tokens[$variable]) ||
			$tokens[$variable][0] !== T_VARIABLE
		) {
			return null;
		}
		$before = $this->previousNonSpace($tokens, $variable);
		while ($before >= 0 && $this->isReferenceOrSpread($tokens[$before])) {
			$before = $this->previousNonSpace($tokens, $before);
		}
		if (
			$before < 0 ||
			!in_array($tokens[$before], ['(', ','], true) ||
			$this->typeBefore($tokens, $variable) !== []
		) {
			return null;
		}
		$after = $this->nextNonSpace($tokens, $index);
		if ($after < 0 || !in_array($tokens[$after], [',', ')'], true)) {
			return null;
		}
		return $tokens[$variable][1];
	}

	// calls PHP 8 turns fatal on a value PHP 7 only warned about; each goes to its legacy_ helper
	private const LEGACY_CALLS = [
		'count',
		'implode',
		'in_array',
		'array_keys',
		'array_values',
		'array_merge',
		'array_key_exists',
		'fgetcsv',
		'fgets',
		'fread',
		'fwrite',
		'fclose',
		'set_error_handler',
	];
	// the array functions a Drupal 7 tree calls, which PHP 8 throws on where PHP 7 warned for a null;
	// array_multisort is out because its by-reference variadic arguments cannot pass through a helper
	public const D7_ARRAY_CALLS = [
		'array_chunk',
		'array_column',
		'array_combine',
		'array_count_values',
		'array_diff',
		'array_diff_assoc',
		'array_diff_key',
		'array_fill_keys',
		'array_filter',
		'array_flip',
		'array_intersect',
		'array_intersect_key',
		'array_is_list',
		'array_key_first',
		'array_key_last',
		'array_map',
		'array_merge_recursive',
		'array_pad',
		'array_pop',
		'array_product',
		'array_push',
		'array_rand',
		'array_reduce',
		'array_replace',
		'array_replace_recursive',
		'array_reverse',
		'array_search',
		'array_shift',
		'array_slice',
		'array_splice',
		'array_sum',
		'array_unique',
		'array_unshift',
		'array_walk',
		'array_walk_recursive',
		'arsort',
		'asort',
		'current',
		'end',
		// not an array function: Drupal 7 code tests what t() returned, which is now an object
		'is_string',
		'htmlspecialchars',
		'htmlentities',
		'htmlspecialchars_decode',
		'html_entity_decode',
		'strpos',
		'stripos',
		'strrpos',
		'strripos',
		'strstr',
		'stristr',
		'strrchr',
		'key',
		'krsort',
		'ksort',
		'max',
		'min',
		'natcasesort',
		'natsort',
		'next',
		'prev',
		'reset',
		'rsort',
		'shuffle',
		'sizeof',
		'sort',
		// not an array function: Drupal 7 code uses what t() returned as an array key
		't',
		'uasort',
		'uksort',
		'usort',
	];
	// a name before one of these is a member, a declaration or a namespace path, not a call
	private const NOT_A_CALL = [
		T_OBJECT_OPERATOR,
		T_NULLSAFE_OBJECT_OPERATOR,
		T_DOUBLE_COLON,
		T_FUNCTION,
		T_NEW,
		T_CONST,
		T_NAMESPACE,
		T_USE,
	];

	/**
	 * Renames each call to a function PHP 8 made fatal on a value PHP 7 accepted to its helper.
	 *
	 * The helper lives in polyfills.php and returns what PHP 7 returned. A file that declares its
	 * own function of the same name keeps its calls, because the rename would send them elsewhere.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 *
	 * @return array<int, string>
	 *   The helper name at each name token index.
	 */
	private function legacyCallSites(array $tokens): array
	{
		$methods = $this->methodParameterLists($tokens);
		$declared = [];
		foreach ($tokens as $index => $token) {
			$name = $this->nextNonSpace($tokens, $index);
			if (!$this->isToken($token, T_FUNCTION) || $name < 0) {
				continue;
			}
			$open = $this->nextNonSpace($tokens, $name);
			if ($this->isToken($tokens[$name], T_STRING) && $open >= 0 && !isset($methods[$open])) {
				$declared[strtolower($tokens[$name][1])] = true;
			}
		}
		$replace = [];
		foreach ($tokens as $index => $token) {
			if (
				!is_array($token) ||
				!in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
			) {
				continue;
			}
			$short = strtolower(ltrim($token[1], '\\'));
			$listEach = $short === 'each' && $this->feedsList($tokens, $index);
			if (
				(!$listEach &&
					!in_array($short, self::LEGACY_CALLS, true) &&
					!in_array($short, $this->legacyCalls, true)) ||
				isset($declared[$short]) ||
				!$this->isCallName($tokens, $index)
			) {
				continue;
			}
			$qualifier = $token[0] === T_NAME_FULLY_QUALIFIED ? '\\' : '';
			$replace[$index] = $qualifier . 'legacy_' . $short;
		}
		return $replace;
	}

	/**
	 * Checks whether a call is the right side of a list() assignment.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   The name token of the call.
	 */
	private function feedsList(array $tokens, int $index): bool
	{
		$equals = $this->previousNonSpace($tokens, $index);
		if ($equals < 0 || $tokens[$equals] !== '=') {
			return false;
		}
		$depth = 0;
		for ($at = $this->previousNonSpace($tokens, $equals); $at >= 0; $at--) {
			if ($tokens[$at] === ')') {
				$depth++;
			} elseif ($tokens[$at] === '(' && --$depth === 0) {
				$before = $this->previousNonSpace($tokens, $at);
				return $before >= 0 && $this->isToken($tokens[$before], T_LIST);
			}
			if ($depth === 0) {
				return false;
			}
		}
		return false;
	}

	/**
	 * Checks whether a name token is followed by a parenthesis and is not a member or declaration.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of the name token.
	 *
	 * @return bool
	 *   True when the name opens a call of a plain function name.
	 */
	private function isCallName(array $tokens, int $index): bool
	{
		$open = $this->nextNonSpace($tokens, $index);
		$prev = $this->previousNonSpace($tokens, $index);
		$member =
			$prev >= 0 &&
			is_array($tokens[$prev]) &&
			in_array($tokens[$prev][0], self::NOT_A_CALL, true);
		return $open >= 0 && $tokens[$open] === '(' && !$member;
	}

	/**
	 * Drops the reference marker from an assignment into `$form_state`.
	 *
	 * Drupal 11 passes the form state as an object, and PHP cannot bind a reference to a dimension
	 * of an object. The value is copied instead, so a later reassignment of the caller's variable
	 * is not seen through the form state.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 *
	 * @return array<int, string>
	 *   An empty string at the marker of each such assignment, and at the space after it.
	 */
	private function formStateReferenceSites(array $tokens): array
	{
		$replace = [];
		foreach ($tokens as $index => $token) {
			if (!$this->isToken($token, T_VARIABLE) || $token[1] !== '$form_state') {
				continue;
			}
			$k = $this->nextNonSpace($tokens, $index);
			if ($k < 0 || $tokens[$k] !== '[') {
				continue;
			}
			while ($k >= 0 && $tokens[$k] === '[') {
				$close = $this->closingBracket($tokens, $k);
				$k = $close === null ? -1 : $this->nextNonSpace($tokens, $close);
			}
			if ($k < 0 || $tokens[$k] !== '=') {
				continue;
			}
			$marker = $this->nextNonSpace($tokens, $k);
			if ($marker >= 0 && $this->isReferenceOrSpread($tokens[$marker])) {
				$replace[$marker] = '';
				if ($this->isToken($tokens[$marker + 1] ?? null, T_WHITESPACE)) {
					$replace[$marker + 1] = '';
				}
			}
		}
		return $replace;
	}

	/**
	 * Casts each `t()` call that is an array key to a string.
	 *
	 * Drupal 7 `t()` returned a string, and Drupal 11 returns an object, which PHP refuses as a
	 * key. A call is a key when it is a whole dimension (`$a[t('x')]`) or is followed by `=>`. A
	 * call used as a value, or inside a larger expression, is left as written.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 *
	 * @return array<int, string>
	 *   The text `(string) t` at the name of each such call.
	 */
	private function translatedKeySites(array $tokens): array
	{
		$replace = [];
		foreach ($tokens as $index => $token) {
			if (
				!$this->isToken($token, T_STRING) ||
				strtolower($token[1]) !== 't' ||
				!$this->isCallName($tokens, $index)
			) {
				continue;
			}
			$close = $this->closingBracket($tokens, $this->nextNonSpace($tokens, $index));
			if ($close === null) {
				continue;
			}
			$after = $this->nextNonSpace($tokens, $close);
			$bracket = $this->previousNonSpace($tokens, $index);
			$base = $bracket >= 0 ? $this->previousNonSpace($tokens, $bracket) : -1;
			$key = $after >= 0 && $this->isToken($tokens[$after], T_DOUBLE_ARROW);
			$dimension =
				$bracket >= 0 &&
				$tokens[$bracket] === '[' &&
				$after >= 0 &&
				$tokens[$after] === ']' &&
				$base >= 0 &&
				(is_array($tokens[$base])
					? $this->isToken($tokens[$base], T_VARIABLE)
					: in_array($tokens[$base], [']', ')'], true));
			if ($key || $dimension) {
				$replace[$index] = '(string) ' . $token[1];
			}
		}
		return $replace;
	}

	/**
	 * Finds the bracket that closes the one at an index.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of an opening parenthesis, bracket or brace.
	 *
	 * @return int|null
	 *   The index of the closing token, or null when the list ends first.
	 */
	private function closingBracket(array $tokens, int $open): ?int
	{
		$depth = 0;
		for ($k = $open, $count = count($tokens); $k < $count; $k++) {
			$token = $tokens[$k];
			if ($token === '(' || $token === '[' || $this->opens($token)) {
				$depth++;
			} elseif (in_array($token, [')', ']', '}'], true) && --$depth === 0) {
				return $k;
			}
		}
		return null;
	}

	/**
	 * Wraps the argument array of each call_user_func_array() in legacy_positional().
	 *
	 * PHP 8 reads a string key as a named argument and fails when no parameter has that name; PHP 7
	 * ignored the key. The wrap is on the argument and not the call, so the callable still resolves
	 * in the caller's scope.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 *
	 * @return array{0: array<int, string>, 1: array<int, string>}
	 *   The text to write before the first token of each argument array, and after its last.
	 */
	private function positionalSites(array $tokens): array
	{
		$before = [];
		$after = [];
		foreach ($tokens as $index => $token) {
			if (
				!$this->isToken($token, T_STRING) ||
				strtolower($token[1]) !== 'call_user_func_array' ||
				!$this->isCallName($tokens, $index)
			) {
				continue;
			}
			$span = $this->secondArgument($tokens, $this->nextNonSpace($tokens, $index));
			if ($span === null) {
				continue;
			}
			[$first, $last] = $span;
			$colon = $this->nextNonSpace($tokens, $first);
			$named =
				$this->isToken($tokens[$first], T_STRING) && $colon >= 0 && $tokens[$colon] === ':';
			if ($named || $this->isToken($tokens[$first], T_ELLIPSIS)) {
				continue;
			}
			$before[$first] = 'legacy_positional(';
			$after[$last] = ')';
		}
		return [$before, $after];
	}

	/**
	 * Finds the first and last significant token of the second argument of a call.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the call's parenthesis.
	 *
	 * @return array{int, int}|null
	 *   The indexes, or null when the call does not have exactly two arguments with content.
	 */
	private function secondArgument(array $tokens, int $open): ?array
	{
		$depth = 0;
		$commas = [];
		$close = null;
		for ($k = $open + 1, $count = count($tokens); $k < $count; $k++) {
			$token = $tokens[$k];
			if ($depth === 0 && $token === ')') {
				$close = $k;
				break;
			}
			if ($depth === 0 && $token === ',') {
				$commas[] = $k;
			} elseif ($token === '(' || $token === '[' || $this->opens($token)) {
				$depth++;
			} elseif (in_array($token, [')', ']', '}'], true)) {
				$depth--;
			}
		}
		if ($close === null || count($commas) !== 1) {
			return null;
		}
		$first = null;
		$last = null;
		for ($k = $commas[0] + 1; $k < $close; $k++) {
			if (
				is_array($tokens[$k]) &&
				in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				continue;
			}
			$first ??= $k;
			$last = $k;
		}
		return $first === null ? null : [$first, $last];
	}

	/**
	 * Rewrites `create_function()` calls whose arguments are string literals into closures.
	 *
	 * The closure is static, because the function that create_function() made had no $this. A
	 * call that cannot become one is refused by line and left as written.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives the calls that cannot become closures.
	 *
	 * @return array<int, string>
	 *   The closure at the name's index and an empty string at each later token of the call.
	 */
	private function createFunctionSites(array $tokens, array &$refused): array
	{
		$replace = [];
		foreach ($tokens as $index => $token) {
			if (
				!is_array($token) ||
				$token[0] !== T_STRING ||
				strtolower($token[1]) !== 'create_function'
			) {
				continue;
			}
			$prev = $this->previousNonSpace($tokens, $index);
			if (
				$prev >= 0 &&
				is_array($tokens[$prev]) &&
				in_array(
					$tokens[$prev][0],
					[T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION],
					true,
				)
			) {
				continue;
			}
			$open = $this->nextNonSpace($tokens, $index);
			if ($open < 0 || $tokens[$open] !== '(') {
				continue;
			}
			$end = $open + 1;
			$depth = 0;
			while ($end < count($tokens)) {
				if ($tokens[$end] === '(') {
					$depth++;
				} elseif ($tokens[$end] === ')') {
					if ($depth === 0) {
						break;
					}
					$depth--;
				}
				$end++;
			}
			$args = [];
			for ($k = $open + 1; $k < $end; $k++) {
				if (is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE) {
					continue;
				}
				$args[] = $tokens[$k];
			}
			if ($end >= count($tokens)) {
				$refused[] = ['line' => $token[2], 'reason' => 'an unclosed create_function call'];
				continue;
			}
			$reason = '';
			$closure = $this->createFunctionClosure($args, $reason);
			if ($closure === null) {
				// the helper runs the body shapes it can read and throws for the rest
				$refused[] = ['line' => $token[2], 'reason' => $reason];
				$replace[$index] = 'legacy_create_function';
				continue;
			}
			$original = '';
			for ($k = $index; $k <= $end; $k++) {
				$original .= is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
			}
			$pad = substr_count($original, "\n") - substr_count($closure, "\n");
			$replace[$index] = $closure . str_repeat("\n", max(0, $pad));
			for ($k = $index + 1; $k <= $end; $k++) {
				$replace[$k] = '';
			}
		}
		return $replace;
	}

	/**
	 * Returns the value of a PHP string literal without interpolation.
	 *
	 * Single quoted literals drop the escapes of the single quote only.
	 *
	 * @param string $raw
	 *   The literal as written, quotes included.
	 *
	 * @return string|null
	 *   The value, or null for a double quoted string with an escape the rewrite does not decode.
	 */
	private function decodeLiteral(string $raw): ?string
	{
		$inner = substr($raw, 1, -1);
		if ($raw[0] === "'") {
			return preg_replace_callback(
				"/\\\\([\\\\'])/",
				static fn(array $match): string => $match[1],
				$inner,
			);
		}
		return $this->decodeDouble($inner);
	}

	/**
	 * Returns the value of the text of a double quoted string, without interpolation.
	 *
	 * `\\`, `\$` and `\"` decode. A backslash before any other character stays, as PHP keeps
	 * it. An escape the rewrite does not decode (`\n`, `\x41`, an octal) has no value here.
	 *
	 * @param string $text
	 *   The text between the quotes, as written.
	 *
	 * @return string|null
	 *   The value, or null for an escape the rewrite does not decode.
	 */
	private function decodeDouble(string $text): ?string
	{
		$decodable = true;
		$value = preg_replace_callback(
			'/\\\\(.?)/s',
			static function (array $match) use (&$decodable): string {
				if (in_array($match[1], ['\\', '$', '"'], true)) {
					return $match[1];
				}
				if (preg_match('/^[ntrvef0-7xu]$/', $match[1]) === 1) {
					$decodable = false;
				}
				return '\\' . $match[1];
			},
			$text,
		);
		return $decodable ? $value : null;
	}

	// neighbours that bind looser than the dot, so a concatenation cannot regroup them
	private const CONCAT_BEFORE = [
		'(',
		'[',
		',',
		';',
		'{',
		'}',
		'=',
		'.',
		'.=',
		'?',
		':',
		'=>',
		'&&',
		'||',
		'??',
		'??=',
		'==',
		'===',
		'!=',
		'!==',
		'<>',
		'<',
		'>',
		'<=',
		'>=',
		'<=>',
		'and',
		'or',
		'xor',
		'return',
		'echo',
	];
	private const CONCAT_AFTER = [
		')',
		']',
		',',
		';',
		'.',
		':',
		'?',
		'=>',
		'}',
		'&&',
		'||',
		'??',
		'==',
		'===',
		'!=',
		'!==',
		'<>',
		'<',
		'>',
		'<=',
		'>=',
		'<=>',
		'and',
		'or',
		'xor',
	];
	private const NOT_CAPTURED = [
		'this',
		'GLOBALS',
		'_COOKIE',
		'_ENV',
		'_FILES',
		'_GET',
		'_POST',
		'_REQUEST',
		'_SERVER',
		'_SESSION',
	];

	/**
	 * Builds the closure that the two arguments of a create_function() call become.
	 *
	 * The parameters are a literal. The body is a literal, or a double quoted string that
	 * interpolates simple variables, `$name` or `{$name}`. An interpolation becomes
	 * ` . $name . ` inside the single-quoted literal of the code it sits in, so the value stays
	 * a string. PHP 5 spliced the value into the code, so the result differs from it only for a
	 * value with a quote or a backslash, which broke or injected code there. The variables are
	 * passed with `use`. A variable that is not interpolated is not captured, as it was not in
	 * scope in the original either.
	 *
	 * @param array<int, string|array{int, string, int}> $args
	 *   The tokens between the parentheses, without whitespace.
	 * @param string $reason
	 *   Receives why the call cannot become a closure.
	 *
	 * @return string|null
	 *   The closure, or null when the call is refused.
	 */
	private function createFunctionClosure(array $args, string &$reason): ?string
	{
		$reason = 'a create_function call with an argument that is not a string literal';
		$groups = [[]];
		foreach ($args as $arg) {
			if ($arg === ',') {
				$groups[] = [];
			} else {
				$groups[count($groups) - 1][] = $arg;
			}
		}
		if (count($groups) !== 2) {
			return null;
		}
		$params = $this->literalValue($groups[0]);
		if ($params === null) {
			return null;
		}
		$body = $this->createFunctionBody($groups[1], $reason);
		if ($body === null) {
			return null;
		}
		preg_match_all('/\$([A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)/', $params, $declared);
		if (array_intersect($body['vars'], [...self::NOT_CAPTURED, ...$declared[1]]) !== []) {
			$reason =
				'a create_function call that interpolates $this, a superglobal or a parameter';
			return null;
		}
		$uses = array_map(static fn(string $name): string => '$' . $name, $body['vars']);
		$use = $uses === [] ? '' : ' use (' . implode(', ', $uses) . ')';
		return 'static function (' . $params . ')' . $use . ' {' . $body['code'] . '}';
	}

	/**
	 * Returns the code of a body argument, with each interpolation written as a concatenation.
	 *
	 * @param array<int, string|array{int, string, int}> $group
	 *   The tokens of the argument.
	 * @param string $reason
	 *   Receives why the argument cannot be read.
	 *
	 * @return array{code: string, vars: array<int, string>}|null
	 *   The code and the variables it interpolates, or null when refused.
	 */
	private function createFunctionBody(array $group, string &$reason): ?array
	{
		$literal = $this->literalValue($group);
		if ($literal !== null) {
			return ['code' => $literal, 'vars' => []];
		}
		$last = count($group) - 1;
		if ($last < 1 || $group[0] !== '"' || $group[$last] !== '"') {
			return null;
		}
		$text = '';
		$points = [];
		$middle = array_slice($group, 1, -1);
		for ($i = 0; $i < count($middle); $i++) {
			$token = $middle[$i];
			if ($this->isToken($token, T_ENCAPSED_AND_WHITESPACE)) {
				$piece = $this->decodeDouble($token[1]);
				if ($piece === null) {
					return null;
				}
				$text .= $piece;
			} elseif (
				$this->isToken($token, T_VARIABLE) &&
				!$this->continuesVariable($middle[$i + 1] ?? null)
			) {
				$points[] = [strlen($text), substr($token[1], 1)];
			} elseif (
				$this->isToken($token, T_CURLY_OPEN) &&
				$this->isToken($middle[$i + 1] ?? null, T_VARIABLE) &&
				($middle[$i + 2] ?? null) === '}'
			) {
				$points[] = [strlen($text), substr($middle[$i + 1][1], 1)];
				$i += 2;
			} else {
				$reason =
					'a create_function call whose string interpolates more than a plain variable';
				return null;
			}
		}
		$refusal = $this->pointsInLiterals($text, $points);
		if ($refusal !== null) {
			$reason = $refusal;
			return null;
		}
		$code = '';
		$from = 0;
		foreach ($points as [$at, $name]) {
			$code .= substr($text, $from, $at - $from) . "' . \$" . $name . " . '";
			$from = $at;
		}
		return [
			'code' => $code . substr($text, $from),
			'vars' => array_values(array_unique(array_column($points, 1))),
		];
	}

	/**
	 * Returns the value of a group that is a single double or single quoted literal.
	 *
	 * @param array<int, string|array{int, string, int}> $group
	 *   The tokens of the argument.
	 *
	 * @return string|null
	 *   The value, or null when the group is not one literal the rewrite can read.
	 */
	private function literalValue(array $group): ?string
	{
		if (count($group) !== 1 || !$this->isToken($group[0], T_CONSTANT_ENCAPSED_STRING)) {
			return null;
		}
		return $this->decodeLiteral($group[0][1]);
	}

	/**
	 * Checks whether a token is an array of a kind.
	 *
	 * @param mixed $token
	 *   The token, or a character.
	 * @param int $kind
	 *   The token kind.
	 *
	 * @return bool
	 *   True when the token is an array of that kind.
	 */
	private function isToken(mixed $token, int $kind): bool
	{
		return is_array($token) && $token[0] === $kind;
	}

	/**
	 * Checks whether the token after a simple variable in a string makes it a longer access.
	 *
	 * @param mixed $next
	 *   The token after the variable, or null.
	 *
	 * @return bool
	 *   True for an offset or a property, which the rewrite refuses.
	 */
	private function continuesVariable(mixed $next): bool
	{
		return $next === '[' ||
			$this->isToken($next, T_OBJECT_OPERATOR) ||
			$this->isToken($next, T_NULLSAFE_OBJECT_OPERATOR);
	}

	/**
	 * Checks each interpolation of a body.
	 *
	 * An interpolation must sit in a single-quoted literal of the body, and the character before
	 * it must not be a backslash. The literal's neighbours must not regroup under concatenation.
	 *
	 * @param string $text
	 *   The body, with the interpolations left out.
	 * @param array<int, array{int, string}> $points
	 *   The offset in the body and the variable name of each interpolation.
	 *
	 * @return string|null
	 *   The refusal, or null when every interpolation is safe.
	 */
	private function pointsInLiterals(string $text, array $points): ?string
	{
		$prefix = '<?php ';
		$tokens = token_get_all($prefix . $text);
		$spans = [];
		$at = 0;
		foreach ($tokens as $token) {
			$length = strlen(is_array($token) ? $token[1] : $token);
			$spans[] = [$at, $at + $length];
			$at += $length;
		}
		foreach ($points as [$offset]) {
			$pos = $offset + strlen($prefix);
			$k = null;
			foreach ($spans as $index => [$from, $to]) {
				if ($from < $pos && $pos < $to) {
					$k = $index;
					break;
				}
			}
			$literal = $k === null ? null : $tokens[$k];
			if (
				!$this->isToken($literal, T_CONSTANT_ENCAPSED_STRING) ||
				!str_starts_with($literal[1], "'") ||
				!str_ends_with($literal[1], "'") ||
				$text[$offset - 1] === '\\'
			) {
				return 'a create_function call that interpolates a value outside a single-quoted ' .
					'literal of its code';
			}
			if (
				!$this->joinsCleanly($this->nextSignificant($tokens, $k, -1), true) ||
				!$this->joinsCleanly($this->nextSignificant($tokens, $k, 1), false)
			) {
				return 'a create_function call that interpolates a value beside an operator that ' .
					'binds tighter than concatenation';
			}
		}
		return null;
	}

	/**
	 * Finds the nearest token that is not whitespace or a comment.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   The index to start after.
	 * @param int $step
	 *   Direction: -1 searches backwards, 1 forwards.
	 *
	 * @return array{int, string, int}|string|null
	 *   The token found, or null at the end of the list.
	 */
	private function nextSignificant(array $tokens, int $index, int $step): array|string|null
	{
		for ($k = $index + $step; $k >= 0 && $k < count($tokens); $k += $step) {
			if (
				!is_array($tokens[$k]) ||
				!in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				return $tokens[$k];
			}
		}
		return null;
	}

	/**
	 * Checks whether a neighbour of a concatenated literal keeps the grouping.
	 *
	 * @param array{int, string, int}|string|null $neighbour
	 *   The token next to the literal, or null at the edge of the body.
	 * @param bool $before
	 *   True for the token before the literal.
	 *
	 * @return bool
	 *   True when the neighbour binds looser than concatenation, or is a tag.
	 */
	private function joinsCleanly(array|string|null $neighbour, bool $before): bool
	{
		if ($neighbour === null) {
			return true;
		}
		if (is_array($neighbour)) {
			if (in_array($neighbour[0], [T_OPEN_TAG, T_CLOSE_TAG], true)) {
				return true;
			}
			$neighbour = $neighbour[1];
		}
		return in_array(
			strtolower($neighbour),
			$before ? self::CONCAT_BEFORE : self::CONCAT_AFTER,
			true,
		);
	}

	/**
	 * Finds the next token that is not whitespace.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   The index to start after.
	 *
	 * @return int
	 *   The index found, or -1 at the end of the list.
	 */
	private function nextNonSpace(array $tokens, int $index): int
	{
		for ($k = $index + 1; $k < count($tokens); $k++) {
			if (!is_array($tokens[$k]) || $tokens[$k][0] !== T_WHITESPACE) {
				return $k;
			}
		}
		return -1;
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

	// the time constants whose uses become an expression; NODE_NEW_LIMIT is a Drupal 7 define per request
	private const TIME_CONSTANTS = ['REQUEST_TIME', 'NODE_NEW_LIMIT'];

	/**
	 * Names the time constant that the token at an index is a use of.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of the token.
	 *
	 * @return string|null
	 *   A name from TIME_CONSTANTS, or null when the token is not a use of one.
	 */
	private function timeConstantAt(array $tokens, int $index): ?string
	{
		foreach (self::TIME_CONSTANTS as $name) {
			if ($this->isTimeConstant($tokens, $index, $name)) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * Checks whether the token at an index is a use of the named time constant.
	 *
	 * A property, a class constant, a function call, a declaration and a named argument share
	 * the name and are not uses.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of the token.
	 * @param string $name
	 *   The constant's name, from TIME_CONSTANTS.
	 *
	 * @return bool
	 *   True for the bare or fully qualified name used as a value.
	 */
	private function isTimeConstant(array $tokens, int $index, string $name): bool
	{
		$token = $tokens[$index];
		$names = [T_STRING => $name, T_NAME_FULLY_QUALIFIED => '\\' . $name];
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

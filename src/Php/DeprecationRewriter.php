<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Php;

/**
 * Rewrites the forms PHP 8.0 to 8.5 deprecate, so legacy code compiles without a message.
 *
 * Each rewrite reads the token list only and keeps every token on its own line, so the output has
 * the input's line count. It covers an implicit nullable parameter type, an optional parameter
 * before a required one, `${name}` in a string, a semicolon after `case` or `default`, a
 * non-canonical cast, and (as an option) a class that has no `AllowDynamicProperties` attribute.
 * A form it cannot prove safe from the tokens stays as written and is listed as refused.
 */
final class DeprecationRewriter
{
	private const NAME_TOKENS = [
		T_STRING,
		T_NAME_QUALIFIED,
		T_NAME_FULLY_QUALIFIED,
		T_NAME_RELATIVE,
		T_ARRAY,
		T_CALLABLE,
	];

	private const MODIFIERS = [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY, T_FINAL];

	private const CASTS = [
		'boolean' => '(bool)',
		'integer' => '(int)',
		'double' => '(float)',
		'binary' => '(string)',
	];

	private const CAST_TOKENS = [T_BOOL_CAST, T_INT_CAST, T_DOUBLE_CAST, T_STRING_CAST];

	private const STRING_BRACES = [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];

	private const LABEL_PREDECESSORS = [';', ':', '{', '}', T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML];

	/**
	 * Constructs a rewriter.
	 *
	 * @param bool $allowDynamicProperties
	 *   Whether a class without the attribute gets `#[\AllowDynamicProperties]`. The attribute
	 *   shows up in reflection, so a caller that reads attributes can turn it off.
	 */
	public function __construct(private readonly bool $allowDynamicProperties = true) {}

	/**
	 * Rewrites every deprecated form in a source.
	 *
	 * @param string $code
	 *   PHP source.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives each form that was left as written, with the line and the reason.
	 *
	 * @return string
	 *   The rewritten source, or the same string when there is nothing to rewrite or the source
	 *   does not tokenize cleanly.
	 */
	public function rewrite(string $code, array &$refused = []): string
	{
		$tokens = token_get_all($code);
		$limit = $this->haltIndex($tokens);
		$bad = $this->untidyLine($tokens, $limit);
		if ($bad !== null) {
			$refused[] = ['line' => $bad, 'reason' => 'the file does not tokenize cleanly'];
			return $code;
		}

		$edit = ['replace' => [], 'before' => [], 'after' => []];
		$this->parameterSites($tokens, $limit, $edit, $refused);
		$this->interpolationSites($tokens, $limit, $edit, $refused);
		$this->labelSites($tokens, $limit, $edit, $refused);
		$this->castSites($tokens, $limit, $edit);
		if ($this->allowDynamicProperties) {
			$this->classSites($tokens, $limit, $edit, $refused);
		}
		if ($edit['replace'] === [] && $edit['before'] === [] && $edit['after'] === []) {
			return $code;
		}

		$out = '';
		foreach ($tokens as $index => $token) {
			$out .=
				($edit['before'][$index] ?? '') .
				($edit['replace'][$index] ?? (is_array($token) ? $token[1] : $token)) .
				($edit['after'][$index] ?? '');
		}
		return $out;
	}

	/**
	 * Finds the index of `__halt_compiler`, after which the file holds data and not code.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 *
	 * @return int
	 *   The index, or the token count when the file has none.
	 */
	private function haltIndex(array $tokens): int
	{
		foreach ($tokens as $index => $token) {
			if (is_array($token) && $token[0] === T_HALT_COMPILER) {
				return $index;
			}
		}
		return count($tokens);
	}

	/**
	 * Finds the first line where the tokens show the source did not tokenize cleanly.
	 *
	 * A bad character, a block comment that never closes, a string that never closes, a heredoc
	 * that never ends and a single quoted string that never closes all count.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $limit
	 *   Index to stop before.
	 *
	 * @return int|null
	 *   The line, or null when every token is well formed.
	 */
	private function untidyLine(array $tokens, int $limit): ?int
	{
		$stack = [];
		$next = 1;
		for ($i = 0; $i < $limit; $i++) {
			$token = $tokens[$i];
			if (!is_array($token)) {
				$top = $stack === [] ? null : $stack[count($stack) - 1];
				if (($token === '"' || $token === '`') && $top !== null && $top[0] === $token) {
					array_pop($stack);
				} elseif ($token === '"' || $token === '`') {
					$stack[] = [$token, $next];
				} elseif ($token === '{' && $top !== null && $top[0] === 'C') {
					$stack[count($stack) - 1][2]++;
				} elseif ($token === '}' && $top !== null && $top[0] === 'C') {
					$stack[count($stack) - 1][2]--;
					if ($stack[count($stack) - 1][2] === 0) {
						array_pop($stack);
					}
				}
				continue;
			}
			[$kind, $text, $line] = $token;
			$next = $line + $this->newlines($text);
			if ($kind === T_BAD_CHARACTER) {
				return $line;
			}
			if (
				in_array($kind, [T_COMMENT, T_DOC_COMMENT], true) &&
				str_starts_with($text, '/*') &&
				(strlen($text) < 4 || !str_ends_with($text, '*/'))
			) {
				return $line;
			}
			if ($kind === T_START_HEREDOC) {
				$stack[] = ['H', $line];
			} elseif ($kind === T_END_HEREDOC) {
				array_pop($stack);
			} elseif (in_array($kind, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
				$stack[] = ['C', $line, 1];
			} elseif ($kind === T_ENCAPSED_AND_WHITESPACE) {
				$top = $stack === [] ? null : $stack[count($stack) - 1];
				if ($top === null || $top[0] === 'C') {
					return $line;
				}
			}
		}
		return $stack === [] ? null : $stack[0][1];
	}

	/**
	 * Counts the line breaks in a text the way the PHP scanner counts them.
	 *
	 * @param string $text
	 *   The text.
	 *
	 * @return int
	 *   The number of `\n`, `\r\n` and lone `\r` breaks.
	 */
	private function newlines(string $text): int
	{
		return (int) preg_match_all('/\r\n|\r|\n/', $text);
	}

	/**
	 * Rewrites the parameter lists.
	 *
	 * That is an implicit nullable type and an optional parameter before a required one.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $limit
	 *   Index to stop before.
	 * @param array{replace: array<int, string>, before: array<int, string>, after: array<int, string>} $edit
	 *   Receives the edits.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives the parameters left as written.
	 */
	private function parameterSites(array $tokens, int $limit, array &$edit, array &$refused): void
	{
		for ($i = 0; $i < $limit; $i++) {
			$open = $this->parameterList($tokens, $i);
			$close = $open === null ? null : $this->matchingParen($tokens, $open);
			if ($open !== null && $close !== null) {
				$this->parameters($tokens, $open, $close, $edit, $refused);
			}
		}
	}

	/**
	 * Finds the parenthesis of the parameter list a `function` or `fn` keyword starts.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of a token.
	 *
	 * @return int|null
	 *   Index of the opening parenthesis, or null when the token starts no parameter list.
	 */
	private function parameterList(array $tokens, int $index): ?int
	{
		$token = $tokens[$index];
		if (!is_array($token) || !in_array($token[0], [T_FUNCTION, T_FN], true)) {
			return null;
		}
		$prev = $this->previousNonBlank($tokens, $index);
		$member = [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];
		if ($prev >= 0 && is_array($tokens[$prev]) && in_array($tokens[$prev][0], $member, true)) {
			return null;
		}
		$next = $this->nextNonBlank($tokens, $index);
		if ($next >= 0 && $this->isAmpersand($tokens[$next])) {
			$next = $this->nextNonBlank($tokens, $next);
		}
		if ($next < 0) {
			return null;
		}
		if ($tokens[$next] === '(') {
			return $next;
		}
		if ($token[0] !== T_FUNCTION || !is_array($tokens[$next])) {
			return null;
		}
		$open = $this->nextNonBlank($tokens, $next);
		return $open >= 0 && $tokens[$open] === '(' ? $open : null;
	}

	/**
	 * Rewrites one parameter list.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $open
	 *   Index of the opening parenthesis.
	 * @param int $close
	 *   Index of the closing parenthesis.
	 * @param array{replace: array<int, string>, before: array<int, string>, after: array<int, string>} $edit
	 *   Receives the edits.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives the parameters left as written.
	 */
	private function parameters(
		array $tokens,
		int $open,
		int $close,
		array &$edit,
		array &$refused,
	): void {
		$params = [];
		$start = $open + 1;
		$depth = 0;
		for ($k = $open + 1; $k <= $close; $k++) {
			$token = $tokens[$k];
			if ($k === $close || ($depth === 0 && $token === ',')) {
				$param = $this->readParameter($tokens, $start, $k);
				if ($param === false) {
					return;
				}
				if ($param !== null) {
					$params[] = $param;
				}
				$start = $k + 1;
			} elseif ($this->isOpener($token)) {
				$depth++;
			} elseif ($token === ')' || $token === ']' || $token === '}') {
				$depth--;
			}
		}

		$requiredAfter = [];
		$seen = false;
		for ($n = count($params) - 1; $n >= 0; $n--) {
			$requiredAfter[$n] = $seen;
			$seen = $seen || ($params[$n]['eq'] === null && !$params[$n]['variadic']);
		}
		foreach ($params as $n => $param) {
			if ($param['eq'] === null) {
				continue;
			}
			$safe = true;
			if ($this->isNullDefault($tokens, $param['eq'], $param['end']) && $param['typed']) {
				$safe = $this->makeNullable($tokens, $param, $edit, $refused);
			}
			if ($requiredAfter[$n] && $safe) {
				$this->dropDefault($tokens, $param['eq'], $param['end'], $edit);
			}
		}
	}

	/**
	 * Reads the parts of one parameter from the tokens between two commas.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $from
	 *   Index of the first token of the parameter.
	 * @param int $to
	 *   Index after the last token, the comma or the closing parenthesis.
	 *
	 * @return array{line: int, eq: int|null, end: int, variadic: bool, typed: bool, typeOk: bool, type: list<int>}|false|null
	 *   Null for an empty slot, false for a parameter the reader cannot make sense of, otherwise
	 *   the line of the variable, the index of the equals sign, of the last token, whether it is variadic,
	 *   whether a type is written, whether every token of the type is understood and the indexes
	 *   of the type tokens.
	 */
	private function readParameter(array $tokens, int $from, int $to): array|false|null
	{
		$line = null;
		$eq = null;
		$end = null;
		$variadic = false;
		$typed = false;
		$typeOk = true;
		$type = [];
		$depth = 0;
		for ($k = $from; $k < $to; $k++) {
			$token = $tokens[$k];
			if ($this->isBlank($token)) {
				continue;
			}
			$end = $k;
			if ($this->isOpener($token)) {
				if ($depth === 0 && $line === null && $token === '(') {
					$typed = true;
					$typeOk = false;
				}
				$depth++;
			} elseif ($token === ')' || $token === ']' || $token === '}') {
				$depth--;
			} elseif ($depth > 0) {
				continue;
			} elseif ($line !== null) {
				if ($token === '=' && $eq === null) {
					$eq = $k;
				}
			} elseif (is_array($token) && $token[0] === T_VARIABLE) {
				$line = $token[2];
			} elseif (is_array($token) && $token[1] === '...') {
				$variadic = true;
			} elseif (
				($this->isAmpersand($token) && $this->isReference($tokens, $k)) ||
				(is_array($token) && in_array($token[0], self::MODIFIERS, true))
			) {
				continue;
			} else {
				$typed = true;
				if ($this->isTypeToken($token)) {
					$type[] = $k;
				} else {
					$typeOk = false;
				}
			}
		}
		if ($end === null) {
			return null;
		}
		if ($line === null) {
			return false;
		}
		return [
			'line' => $line,
			'eq' => $eq,
			'end' => $end,
			'variadic' => $variadic,
			'typed' => $typed,
			'typeOk' => $typeOk,
			'type' => $type,
		];
	}

	/**
	 * Checks whether a token can be part of a parameter type this rewriter understands.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 *
	 * @return bool
	 *   True for a name, `array`, `callable`, a question mark, a union bar or an intersection
	 *   ampersand.
	 */
	private function isTypeToken(string|array $token): bool
	{
		if (is_array($token)) {
			return in_array($token[0], self::NAME_TOKENS, true) || $this->isAmpersand($token);
		}
		return $token === '?' || $token === '|';
	}

	/**
	 * Gives a typed parameter whose default is null a nullable type.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param array{line: int, eq: int|null, end: int, variadic: bool, typed: bool, typeOk: bool, type: list<int>} $param
	 *   The parameter.
	 * @param array{replace: array<int, string>, before: array<int, string>, after: array<int, string>} $edit
	 *   Receives the edits.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives the parameter when its type cannot be made nullable.
	 *
	 * @return bool
	 *   True when the parameter accepts null afterwards, so dropping its default keeps the
	 *   meaning. False when the type is not understood or cannot take null.
	 */
	private function makeNullable(array $tokens, array $param, array &$edit, array &$refused): bool
	{
		if (!$param['typeOk'] || $param['type'] === []) {
			return false;
		}
		$type = $param['type'];
		$names = [];
		$union = false;
		$intersection = false;
		foreach ($type as $at) {
			$token = $tokens[$at];
			if ($token === '|') {
				$union = true;
			} elseif ($this->isAmpersand($token)) {
				$intersection = true;
			} elseif ($token !== '?') {
				$names[] = strtolower(ltrim($token[1], '\\'));
			}
		}
		if ($tokens[$type[0]] === '?' || in_array('null', $names, true) || $names === ['mixed']) {
			return true;
		}
		if ($union && !$intersection) {
			$edit['after'][$type[count($type) - 1]] = '|null';
			return true;
		}
		if ($intersection && !$union) {
			$refused[] = [
				'line' => $param['line'],
				'reason' => 'an intersection type cannot be made nullable',
			];
			return false;
		}
		if (count($type) === 1) {
			$edit['before'][$type[0]] = '?';
			return true;
		}
		return false;
	}

	/**
	 * Checks whether the default of a parameter is the constant null and nothing else.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $eq
	 *   Index of the equals sign.
	 * @param int $end
	 *   Index of the last token of the parameter.
	 *
	 * @return bool
	 *   True for `= null` in any case.
	 */
	private function isNullDefault(array $tokens, int $eq, int $end): bool
	{
		$value = $this->nextNonBlank($tokens, $eq);
		return $value === $end &&
			is_array($tokens[$value]) &&
			$tokens[$value][0] === T_STRING &&
			strtolower($tokens[$value][1]) === 'null';
	}

	/**
	 * Removes a default value and the whitespace before the equals sign, keeping the line breaks.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $eq
	 *   Index of the equals sign.
	 * @param int $end
	 *   Index of the last token of the parameter.
	 * @param array{replace: array<int, string>, before: array<int, string>, after: array<int, string>} $edit
	 *   Receives the edits.
	 */
	private function dropDefault(array $tokens, int $eq, int $end, array &$edit): void
	{
		$start = $eq;
		if (is_array($tokens[$eq - 1]) && $tokens[$eq - 1][0] === T_WHITESPACE) {
			$start = $eq - 1;
		}
		for ($k = $start; $k <= $end; $k++) {
			$text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
			$edit['replace'][$k] = str_repeat("\n", $this->newlines($text));
		}
	}

	/**
	 * Rewrites `${name}` and `${name[expr]}` in strings to `{$name}` and `{$name[expr]}`.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $limit
	 *   Index to stop before.
	 * @param array{replace: array<int, string>, before: array<int, string>, after: array<int, string>} $edit
	 *   Receives the edits.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives each `${expr}` that names a variable by an expression.
	 */
	private function interpolationSites(
		array $tokens,
		int $limit,
		array &$edit,
		array &$refused,
	): void {
		for ($i = 0; $i < $limit; $i++) {
			$token = $tokens[$i];
			if (!is_array($token) || $token[0] !== T_DOLLAR_OPEN_CURLY_BRACES) {
				continue;
			}
			$next = $tokens[$i + 1] ?? null;
			if (is_array($next) && $next[0] === T_STRING_VARNAME) {
				$edit['replace'][$i] = '{$';
			} else {
				$refused[] = [
					'line' => $token[2],
					'reason' => 'a variable name given by an expression in a string',
				];
			}
		}
	}

	/**
	 * Turns the semicolon that ends a `case` or `default` label into a colon.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $limit
	 *   Index to stop before.
	 * @param array{replace: array<int, string>, before: array<int, string>, after: array<int, string>} $edit
	 *   Receives the edits.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives each label whose end was not found.
	 */
	private function labelSites(array $tokens, int $limit, array &$edit, array &$refused): void
	{
		$frames = [];
		$enum = false;
		for ($i = 0; $i < $limit; $i++) {
			$token = $tokens[$i];
			if ($token === '{') {
				$frames[] = $enum ? 'enum' : 'other';
				$enum = false;
			} elseif (is_array($token) && in_array($token[0], self::STRING_BRACES, true)) {
				$frames[] = 'other';
			} elseif ($token === '}') {
				array_pop($frames);
			} elseif (is_array($token) && $token[0] === T_ENUM) {
				$enum = true;
			} elseif (is_array($token) && in_array($token[0], [T_CASE, T_DEFAULT], true)) {
				if ($frames !== [] && $frames[count($frames) - 1] === 'enum') {
					continue;
				}
				$prev = $this->previousNonBlank($tokens, $i);
				if ($prev < 0 || !$this->isLabelPredecessor($tokens[$prev])) {
					continue;
				}
				$semicolon =
					$token[0] === T_DEFAULT
						? $this->defaultEnd($tokens, $i)
						: $this->caseEnd($tokens, $i, $limit, $token[2], $refused);
				if ($semicolon !== null) {
					$edit['replace'][$semicolon] = ':';
				}
			}
		}
	}

	/**
	 * Checks whether a token can come before a `case` or `default` label.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 *
	 * @return bool
	 *   True for the end of a statement, a brace, a colon or a tag.
	 */
	private function isLabelPredecessor(string|array $token): bool
	{
		return in_array(is_array($token) ? $token[0] : $token, self::LABEL_PREDECESSORS, true);
	}

	/**
	 * Finds the semicolon of a `default;` label.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of the `default` keyword.
	 *
	 * @return int|null
	 *   Index of the semicolon, or null when the next token is something else.
	 */
	private function defaultEnd(array $tokens, int $index): ?int
	{
		$next = $this->nextNonBlank($tokens, $index);
		return $next >= 0 && $tokens[$next] === ';' ? $next : null;
	}

	/**
	 * Finds the semicolon that ends a `case` label.
	 *
	 * The label ends at the first colon or semicolon outside brackets that no ternary question
	 * mark claims.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of the `case` keyword.
	 * @param int $limit
	 *   Index to stop before.
	 * @param int $line
	 *   Line of the keyword.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives the label when its end is not found.
	 *
	 * @return int|null
	 *   Index of the semicolon, or null when the label already ends in a colon.
	 */
	private function caseEnd(
		array $tokens,
		int $index,
		int $limit,
		int $line,
		array &$refused,
	): ?int {
		$depth = 0;
		$ternary = 0;
		for ($k = $index + 1; $k < $limit; $k++) {
			$token = $tokens[$k];
			if ($this->isOpener($token)) {
				$depth++;
			} elseif ($token === ')' || $token === ']' || $token === '}') {
				if ($depth === 0) {
					break;
				}
				$depth--;
			} elseif ($depth > 0) {
				continue;
			} elseif ($token === '?') {
				$ternary++;
			} elseif ($token === ':') {
				if ($ternary === 0) {
					return null;
				}
				$ternary--;
			} elseif ($token === ';') {
				return $k;
			} elseif (is_array($token) && $token[0] === T_CLOSE_TAG) {
				break;
			}
		}
		$refused[] = ['line' => $line, 'reason' => 'a case label whose end was not found'];
		return null;
	}

	/**
	 * Rewrites the non-canonical casts to their canonical names.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $limit
	 *   Index to stop before.
	 * @param array{replace: array<int, string>, before: array<int, string>, after: array<int, string>} $edit
	 *   Receives the edits.
	 */
	private function castSites(array $tokens, int $limit, array &$edit): void
	{
		for ($i = 0; $i < $limit; $i++) {
			$token = $tokens[$i];
			if (!is_array($token) || !in_array($token[0], self::CAST_TOKENS, true)) {
				continue;
			}
			$name = strtolower(trim(substr($token[1], 1, -1)));
			if (isset(self::CASTS[$name])) {
				$edit['replace'][$i] = self::CASTS[$name];
			}
		}
	}

	/**
	 * Adds `#[\AllowDynamicProperties]` before each class declaration that lacks it.
	 *
	 * The attribute goes before any `final` or `abstract` modifier, as PHP requires, and after
	 * `new` for an anonymous class with no attributes. A readonly class is refused, because the
	 * attribute is an error there.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $limit
	 *   Index to stop before.
	 * @param array{replace: array<int, string>, before: array<int, string>, after: array<int, string>} $edit
	 *   Receives the edits.
	 * @param array<int, array{line: int, reason: string}> $refused
	 *   Receives each readonly class.
	 */
	private function classSites(array $tokens, int $limit, array &$edit, array &$refused): void
	{
		for ($i = 0; $i < $limit; $i++) {
			$token = $tokens[$i];
			if (!is_array($token) || $token[0] !== T_CLASS) {
				continue;
			}
			$prev = $this->previousNonBlank($tokens, $i);
			if ($prev >= 0 && is_array($tokens[$prev]) && $tokens[$prev][0] === T_DOUBLE_COLON) {
				continue;
			}
			$start = $i;
			$readonly = false;
			$before = $prev;
			while (
				$before >= 0 &&
				is_array($tokens[$before]) &&
				in_array($tokens[$before][0], [T_FINAL, T_ABSTRACT, T_READONLY], true)
			) {
				$readonly = $readonly || $tokens[$before][0] === T_READONLY;
				$start = $before;
				$before = $this->previousNonBlank($tokens, $before);
			}
			$anonymous =
				$before >= 0 && is_array($tokens[$before]) && $tokens[$before][0] === T_NEW;
			$next = $this->nextNonBlank($tokens, $i);
			$named = $next >= 0 && is_array($tokens[$next]) && $tokens[$next][0] === T_STRING;
			if (!$anonymous && !$named) {
				continue;
			}
			if ($readonly) {
				$refused[] = [
					'line' => $token[2],
					'reason' => 'a readonly class cannot take the AllowDynamicProperties attribute',
				];
				continue;
			}
			if (!$anonymous && $this->hasAllowAttribute($tokens, $before)) {
				continue;
			}
			$edit['before'][$start] = '#[\AllowDynamicProperties] ';
		}
	}

	/**
	 * Checks whether the attribute groups that end at an index include `AllowDynamicProperties`.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   Index of the token before the declaration.
	 *
	 * @return bool
	 *   True when a group names the attribute, or when the groups cannot be read, so nothing is
	 *   added twice or on a guess.
	 */
	private function hasAllowAttribute(array $tokens, int $at): bool
	{
		while ($at >= 0 && $tokens[$at] === ']') {
			$depth = 0;
			$group = null;
			for ($k = $at; $k >= 0; $k--) {
				$token = $tokens[$k];
				if ($token === ']') {
					$depth++;
				} elseif ($token === '[' || (is_array($token) && $token[0] === T_ATTRIBUTE)) {
					$depth--;
					if ($depth === 0) {
						$group = is_array($token) ? $k : null;
						break;
					}
				}
			}
			if ($group === null) {
				return true;
			}
			$level = 0;
			for ($k = $group; $k <= $at; $k++) {
				$token = $tokens[$k];
				if ($this->isOpener($token)) {
					$level++;
				} elseif ($token === ')' || $token === ']' || $token === '}') {
					$level--;
				} elseif ($level === 1 && is_array($token)) {
					$prev = $this->previousNonBlank($tokens, $k);
					$head =
						$tokens[$prev] === ',' ||
						(is_array($tokens[$prev]) && $tokens[$prev][0] === T_ATTRIBUTE);
					if ($head && strtolower(ltrim($token[1], '\\')) === 'allowdynamicproperties') {
						return true;
					}
				}
			}
			$at = $this->previousNonBlank($tokens, $group);
		}
		return false;
	}

	/**
	 * Checks whether a token opens a bracket level.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 *
	 * @return bool
	 *   True for a parenthesis, a bracket, a brace, a string brace or an attribute start.
	 */
	private function isOpener(string|array $token): bool
	{
		return $token === '(' ||
			$token === '[' ||
			$token === '{' ||
			(is_array($token) &&
				in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE], true));
	}

	/**
	 * Checks whether a token is whitespace or a comment.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 *
	 * @return bool
	 *   True for whitespace and both comment kinds.
	 */
	private function isBlank(string|array $token): bool
	{
		return is_array($token) &&
			in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
	}

	/**
	 * Checks whether a token is an ampersand in either form PHP 8.1 lexes.
	 *
	 * @param string|array{int, string, int} $token
	 *   The token.
	 *
	 * @return bool
	 *   True for a reference marker or an intersection type ampersand.
	 */
	private function isAmpersand(string|array $token): bool
	{
		return $token === '&' ||
			(is_array($token) &&
				in_array(
					$token[0],
					[
						T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG,
						T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG,
					],
					true,
				));
	}

	/**
	 * Checks whether the ampersand at an index marks a reference and not an intersection type.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $index
	 *   Index of an ampersand.
	 *
	 * @return bool
	 *   True when a variable or a spread follows it.
	 */
	private function isReference(array $tokens, int $index): bool
	{
		$next = $this->nextNonBlank($tokens, $index);
		return $next >= 0 &&
			is_array($tokens[$next]) &&
			($tokens[$next][0] === T_VARIABLE || $tokens[$next][1] === '...');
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
	 * @return int
	 *   The index found, or -1 at the end of the list.
	 */
	private function nextNonBlank(array $tokens, int $index): int
	{
		for ($k = $index + 1, $count = count($tokens); $k < $count; $k++) {
			if (!$this->isBlank($tokens[$k])) {
				return $k;
			}
		}
		return -1;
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
	 *   The index found, or -1 when only blanks precede it.
	 */
	private function previousNonBlank(array $tokens, int $index): int
	{
		for ($k = $index - 1; $k >= 0; $k--) {
			if (!$this->isBlank($tokens[$k])) {
				return $k;
			}
		}
		return -1;
	}
}

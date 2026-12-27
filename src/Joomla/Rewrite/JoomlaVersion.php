<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Rewrite;

/**
 * Makes a Joomla 3 package's installer and version checks pass on Joomla 6.
 *
 * An installer script's `$maximumJoomlaVersion` property becomes `'99'`, so the installer accepts
 * the newer Joomla. In a package written for Joomla 3, a read of the `JVERSION` constant becomes
 * `'3.10.12'`, the version the code was written for, and `new JVersion` names the class that
 * reports it: Joomla 4 has declared its own `JVersion` before a host can replace it. A
 * constant declaration, a class constant, a
 * method or property named `JVERSION`, and a call to one stay as written, and so do strings and
 * comments.
 */
final class JoomlaVersion
{
	/**
	 * The value the installer's maximum version becomes.
	 */
	private const MAXIMUM = "'99'";

	/**
	 * The value a Joomla 3 package reads for `JVERSION`.
	 */
	private const JOOMLA_3 = "'3.10.12'";

	/**
	 * What a later package's installer reads for `JVERSION`, to meet a minimum patch release.
	 */
	private const INSTALLER_VERSION = '\\Drupflare\\Anachron\\Joomla\\Calls::installerVersion()';

	/**
	 * The class a Joomla 3 package makes for `new JVersion`.
	 */
	private const JVERSION_CLASS = '\\Drupflare\\Anachron\\Joomla\\Legacy\\JVersion';

	/**
	 * The call an installer makes instead of extension_loaded().
	 */
	private const EXTENSION_LOADED = '\\Drupflare\\Anachron\\Joomla\\Calls::extensionLoaded';

	/**
	 * Modifiers that open a property declaration.
	 */
	private const MODIFIERS = [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_VAR, T_STATIC];

	/**
	 * Tokens after which a `JVERSION` name is not a read of the constant.
	 */
	private const NOT_A_READ_AFTER = [
		T_OBJECT_OPERATOR,
		T_NULLSAFE_OBJECT_OPERATOR,
		T_DOUBLE_COLON,
		T_FUNCTION,
		T_CONST,
	];

	/**
	 * Tokens the scan steps over.
	 */
	private const SPACE = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

	/**
	 * Rewrites the installer maximum version and, for a Joomla 3 package, the `JVERSION` reads.
	 *
	 * @param string $code
	 *   PHP source.
	 * @param bool $joomla3
	 *   True when the file belongs to a package written for Joomla 3.
	 * @param bool $installer
	 *   True for a script a manifest names as its installer script.
	 *
	 * @return string
	 *   The rewritten source, or the same string when nothing matches.
	 */
	public function rewrite(string $code, bool $joomla3, bool $installer = false): string
	{
		$tokens = token_get_all($code);
		$replace = [];

		foreach ($tokens as $index => $token) {
			if (!is_array($token)) {
				continue;
			}

			if ($token[0] === T_VARIABLE && $token[1] === '$maximumJoomlaVersion') {
				$value = $this->maximumValue($tokens, $index);

				if ($value !== null) {
					$replace[$value] = self::MAXIMUM;
				}

				continue;
			}

			if (
				$joomla3 &&
				$token[0] === T_STRING &&
				$token[1] === 'JVERSION' &&
				$this->isRead($tokens, $index)
			) {
				$replace[$index] = self::JOOMLA_3;
				continue;
			}

			if (
				$joomla3 &&
				in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) &&
				strtolower(ltrim($token[1], '\\')) === 'jversion' &&
				$this->isMade($tokens, $index)
			) {
				$replace[$index] = self::JVERSION_CLASS;
				continue;
			}

			if (!$installer) {
				continue;
			}

			if (
				$token[0] === T_STRING &&
				$token[1] === 'JVERSION' &&
				$this->isRead($tokens, $index) &&
				!$this->isDeclaredValue($tokens, $index)
			) {
				$replace[$index] = self::INSTALLER_VERSION;
			} elseif (
				in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) &&
				strtolower(ltrim($token[1], '\\')) === 'extension_loaded' &&
				$this->isCall($tokens, $index)
			) {
				$replace[$index] = self::EXTENSION_LOADED;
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
	 * Finds the string literal a property declaration of `$maximumJoomlaVersion` assigns.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param int $variable
	 *   Index of the variable.
	 *
	 * @return int|null
	 *   Index of the string literal, or null when the variable is not a declared property assigned
	 *   a string.
	 */
	private function maximumValue(array $tokens, int $variable): ?int
	{
		$modifier = $this->previous($tokens, $variable);

		if (
			$modifier === null ||
			!is_array($tokens[$modifier]) ||
			!in_array($tokens[$modifier][0], self::MODIFIERS, true)
		) {
			return null;
		}

		$equals = $this->next($tokens, $variable);

		if ($equals === null || $tokens[$equals] !== '=') {
			return null;
		}

		$value = $this->next($tokens, $equals);

		if (
			$value === null ||
			!is_array($tokens[$value]) ||
			$tokens[$value][0] !== T_CONSTANT_ENCAPSED_STRING
		) {
			return null;
		}

		return $value;
	}

	/**
	 * Checks whether a name follows `new`.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param int $name
	 *   Index of the name.
	 */
	private function isMade(array $tokens, int $name): bool
	{
		$before = $this->previous($tokens, $name);

		return $before !== null && is_array($tokens[$before]) && $tokens[$before][0] === T_NEW;
	}

	/**
	 * Checks whether a `JVERSION` name is a read of the constant.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param int $name
	 *   Index of the name.
	 *
	 * @return bool
	 *   False for a declaration, a member, or a call.
	 */
	private function isRead(array $tokens, int $name): bool
	{
		$before = $this->previous($tokens, $name);
		$after = $this->next($tokens, $name);

		if ($after !== null && $tokens[$after] === '(') {
			return false;
		}

		return $before === null ||
			!is_array($tokens[$before]) ||
			!in_array($tokens[$before][0], self::NOT_A_READ_AFTER, true);
	}

	/**
	 * Finds the next token that is not whitespace or a comment.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param int $from
	 *   Index to start after.
	 *
	 * @return int|null
	 *   The index, or null at the end.
	 */
	private function next(array $tokens, int $from): ?int
	{
		for ($at = $from + 1, $n = count($tokens); $at < $n; $at++) {
			if (!$this->isSpace($tokens[$at])) {
				return $at;
			}
		}

		return null;
	}

	/**
	 * Finds the token before an index that is not whitespace or a comment.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param int $from
	 *   Index to start before.
	 *
	 * @return int|null
	 *   The index, or null at the start.
	 */
	private function previous(array $tokens, int $from): ?int
	{
		for ($at = $from - 1; $at >= 0; $at--) {
			if (!$this->isSpace($tokens[$at])) {
				return $at;
			}
		}

		return null;
	}

	/**
	 * Checks whether a token is whitespace or a comment.
	 *
	 * @param mixed $token
	 *   A token as `token_get_all()` gives it.
	 *
	 * @return bool
	 *   True for a token the scan steps over.
	 */
	private function isSpace(mixed $token): bool
	{
		return is_array($token) && in_array($token[0], self::SPACE, true);
	}

	/**
	 * Checks whether a name is a property's declared value, where a call is not allowed.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param int $name
	 *   The name token.
	 */
	private function isDeclaredValue(array $tokens, int $name): bool
	{
		$equals = $this->previous($tokens, $name);
		$variable = $equals === null ? null : $this->previous($tokens, $equals);
		$modifier = $variable === null ? null : $this->previous($tokens, $variable);

		return $modifier !== null &&
			$tokens[$equals] === '=' &&
			is_array($tokens[$modifier]) &&
			in_array($tokens[$modifier][0], self::MODIFIERS, true);
	}

	/**
	 * Checks whether a name opens a call of a plain function.
	 *
	 * @param array<int, mixed> $tokens
	 *   The token list.
	 * @param int $name
	 *   The name token.
	 */
	private function isCall(array $tokens, int $name): bool
	{
		$before = $this->previous($tokens, $name);
		$after = $this->next($tokens, $name);

		return $after !== null &&
			$tokens[$after] === '(' &&
			($before === null ||
				!is_array($tokens[$before]) ||
				!in_array($tokens[$before][0], self::NOT_A_READ_AFTER, true));
	}
}

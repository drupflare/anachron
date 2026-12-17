<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Compat;

use Drupal\Component\Utility\Unicode as CoreUnicode;

/**
 * Restores the Unicode statics Drupal 9 removed, with the Drupal 8.9 behaviour.
 *
 * Core keeps ucfirst(), lcfirst() and ucwords(), so this class inherits them.
 */
class Unicode extends CoreUnicode
{
	/**
	 * Counts the characters in a UTF-8 string.
	 */
	public static function strlen(string $text): int
	{
		return mb_strlen($text, 'UTF-8');
	}

	/**
	 * Converts a UTF-8 string to uppercase.
	 */
	public static function strtoupper(string $text): string
	{
		return mb_strtoupper($text, 'UTF-8');
	}

	/**
	 * Converts a UTF-8 string to lowercase.
	 */
	public static function strtolower(string $text): string
	{
		return mb_strtolower($text, 'UTF-8');
	}

	/**
	 * Returns part of a UTF-8 string, counted in characters.
	 */
	public static function substr(string $text, int $start, ?int $length = null): string
	{
		return mb_substr($text, $start, $length, 'UTF-8');
	}
}

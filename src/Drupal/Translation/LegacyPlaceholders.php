<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Translation;

use Drupal\Core\Render\Markup;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * Rewrites the Drupal 7 `!placeholder` of a string and its arguments for Drupal 11.
 *
 * Drupal 7 inserted a `!` value as it was. Drupal 11 warns about the key and drops it, so the
 * string keeps the placeholder text. Here the value becomes markup under an `@!name` key, which
 * Drupal 11 inserts without escaping and in the same pass as every other placeholder.
 */
final class LegacyPlaceholders
{
	/**
	 * Whether the rewrite was recorded in this process.
	 */
	private static bool $noted = false;

	/**
	 * Lets the next rewrite be recorded again.
	 */
	public static function forget(): void
	{
		self::$noted = false;
	}

	/**
	 * Tells whether any argument key starts with `!` or any value is null.
	 *
	 * @param array<array-key, mixed> $args
	 *   The placeholder arguments.
	 */
	public static function has(array $args): bool
	{
		foreach ($args as $key => $value) {
			if ($value === null || (is_string($key) && str_starts_with($key, '!'))) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Rewrites each `!` placeholder of a string and its arguments.
	 *
	 * @param string $string
	 *   The string that holds the placeholders.
	 * @param array<array-key, mixed> $args
	 *   The placeholder arguments.
	 *
	 * @return array{0: string, 1: array<array-key, mixed>}
	 *   The string and the arguments, with `!name` replaced by `@!name` in both.
	 */
	public static function convert(string $string, array $args): array
	{
		$renames = [];
		foreach ($args as $key => $value) {
			// drupal 7 printed null as nothing; core 11 fails on it
			if ($value === null) {
				$args[$key] = $value = '';
			}
			if (!is_string($key) || !str_starts_with($key, '!')) {
				continue;
			}
			unset($args[$key]);
			$renames[$key] = '@' . $key;
			$args['@' . $key] = Markup::create(
				is_scalar($value) || $value instanceof \Stringable ? (string) $value : '',
			);
		}
		if ($renames !== [] && !self::$noted) {
			self::$noted = true;
			CompatibilityRecord::note(
				'placeholder !',
				CompatibilityRecord::PRESERVED,
				'a ! placeholder inserts its value without escaping, as Drupal 7 did',
			);
		}
		return [strtr($string, $renames), $args];
	}

	/**
	 * Puts each `!` value into the string and drops its argument, for a log message.
	 *
	 * The logger reads `@`, `%` and `:` keys only, and stores the message as a template.
	 *
	 * @param string $message
	 *   The message that holds the placeholders.
	 * @param array<array-key, mixed> $variables
	 *   The message variables.
	 *
	 * @return array{0: string, 1: array<array-key, mixed>}
	 *   The message with each `!name` replaced by its value, and the other variables.
	 */
	public static function inline(string $message, array $variables): array
	{
		$values = [];
		foreach ($variables as $key => $value) {
			if (is_string($key) && str_starts_with($key, '!')) {
				unset($variables[$key]);
				$values[$key] =
					is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
			}
		}
		return [strtr($message, $values), $variables];
	}
}

<?php

/**
 * @file
 * Drupal 7 functions from includes/token.
 */

declare(strict_types=1);

use Drupal\Core\Render\BubbleableMetadata;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;

if (!function_exists('token_generate')) {
	/**
	 * Generates replacement values for one token type, as Drupal 7's token_generate() did.
	 *
	 * @param string $type
	 *   The token type, such as 'node'.
	 * @param array $tokens
	 *   The raw tokens of that type, keyed by name.
	 * @param array $data
	 *   Objects keyed by token type.
	 * @param array $options
	 *   Options such as 'clear' and 'callback'.
	 *
	 * @return array
	 *   Replacement values keyed by the raw token text.
	 */
	function token_generate($type, array $tokens, array $data = [], array $options = [])
	{
		return \Drupal::token()->generate(
			$type,
			$tokens,
			array_map(LegacyEntity::unwrap(...), $data),
			$options,
			new BubbleableMetadata(),
		);
	}
}

if (!function_exists('token_replace')) {
	/**
	 * Replaces the tokens in a string, as Drupal 7's token_replace() did.
	 *
	 * @param string $text
	 *   The text that may contain tokens.
	 * @param array $data
	 *   Objects keyed by token type.
	 * @param array $options
	 *   Options such as 'clear', 'sanitize' and 'callback'. A false 'sanitize' leaves the values
	 *   unescaped. A 'callback' receives the replacements as strings, as it did in Drupal 7.
	 *
	 * @return string
	 *   The text with tokens replaced.
	 */
	function token_replace($text, array $data = [], array $options = [])
	{
		$sanitize = $options['sanitize'] ?? true;
		unset($options['sanitize']);
		$callback = $options['callback'] ?? null;
		if ($callback !== null) {
			$options['callback'] = static function (
				array &$replacements,
				array $data,
				array $options,
			) use ($callback): void {
				$strings = array_map(
					static fn(mixed $value): string => (string) $value,
					$replacements,
				);
				$callback($strings, $data, $options);
				$replacements = $strings;
			};
		}
		$token = \Drupal::token();
		// core's token hooks are typed for the drupal 11 entity behind a drupal 7 view
		$data = array_map(LegacyEntity::unwrap(...), $data);
		return $sanitize
			? $token->replace((string) $text, $data, $options)
			: $token->replacePlain((string) $text, $data, $options);
	}
}

if (!function_exists('token_scan')) {
	/**
	 * Finds the token-like patterns in a string, as Drupal 7's token_scan() did.
	 *
	 * @param string $text
	 *   The text to scan.
	 *
	 * @return array
	 *   The raw tokens grouped by type, then by name.
	 */
	function token_scan($text)
	{
		return \Drupal::token()->scan((string) $text);
	}
}

if (!function_exists('token_find_with_prefix')) {
	/**
	 * Returns the tokens that start with a prefix, as Drupal 7's token_find_with_prefix() did.
	 *
	 * @param array $tokens
	 *   Raw tokens keyed by their text after the type, such as 'author:name'.
	 * @param string $prefix
	 *   The first segment to match.
	 * @param string $delimiter
	 *   The separator between segments.
	 *
	 * @return array
	 *   The matching raw tokens keyed by the segment after the prefix.
	 */
	function token_find_with_prefix(array $tokens, $prefix, $delimiter = ':')
	{
		return \Drupal::token()->findWithPrefix($tokens, $prefix, $delimiter);
	}
}

if (!function_exists('token_info')) {
	/**
	 * Returns the token metadata, as Drupal 7's token_info() did.
	 *
	 * @return array
	 *   Token information grouped by token type.
	 */
	function token_info()
	{
		return \Drupal::token()->getInfo();
	}
}

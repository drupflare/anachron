<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Component\Render\MarkupInterface;

/**
 * Turns translatable markup in Drupal 7 info data back into the strings Drupal 7 code expects.
 *
 * Drupal 7's t() returned a string, so an info hook such as hook_entity_property_info() could
 * hold `t('User')` in a label and the Entity API could read `$label[0]`. Drupal 11's t() returns
 * a TranslatableMarkup object, which has no string offsets and is not a string to is_string() or
 * a strict comparison. Only the hooks listed by applies() are converted, because their data is
 * read by Drupal 7 code as plain strings.
 */
final class LegacyStrings
{
	/**
	 * Tells whether the data of a hook is read as plain strings.
	 *
	 * Views reads the titles in its data and plugin hooks as strings and translates them again.
	 *
	 * @param string $hook
	 *   The hook name without the hook_ prefix, or the type of an alter.
	 */
	public static function applies(string $hook): bool
	{
		return str_ends_with($hook, '_info') ||
			str_ends_with($hook, '_info_alter') ||
			str_starts_with($hook, 'views_');
	}

	/**
	 * Replaces each markup object in a value with its string, at any depth of arrays.
	 *
	 * @param mixed $value
	 *   An info array, or any value.
	 *
	 * @return mixed
	 *   The same value with the markup objects as strings. Other objects are left as they are.
	 */
	public static function plain(mixed $value): mixed
	{
		if ($value instanceof MarkupInterface) {
			return (string) $value;
		}
		if (is_array($value)) {
			foreach ($value as $key => $item) {
				if ($item instanceof MarkupInterface || is_array($item)) {
					$value[$key] = self::plain($item);
				}
			}
		}
		return $value;
	}
}

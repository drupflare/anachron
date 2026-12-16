<?php

/**
 * @file
 * Drupal 7 functions from modules/locale.
 */

declare(strict_types=1);

use Drupflare\Anachron\Php\CompatibilityRecord;

if (!function_exists('locale_language_list')) {
	/**
	 * Returns language names keyed by code, as Drupal 7's locale_language_list() did.
	 *
	 * @param string $field
	 *   Translated names for 'name', or another language property.
	 * @param bool $all
	 *   Whether to include disabled languages.
	 *
	 * @return array
	 *   The values keyed by language code.
	 */
	function locale_language_list($field = 'name', $all = false)
	{
		if ($all) {
			$languages = language_list();
		} else {
			$languages = language_list('enabled')[1] ?? [];
		}
		$list = [];
		foreach ($languages as $language) {
			$list[$language->language] = $field === 'name' ? $language->name : $language->$field;
		}
		return $list;
	}
}

if (!function_exists('locale_language_name')) {
	/**
	 * Returns the name of an enabled language, or 'All' when the code is empty or unknown.
	 *
	 * @param string $lang
	 *   The language code.
	 *
	 * @return string
	 *   The language name.
	 */
	function locale_language_name($lang)
	{
		$list = locale_language_list();
		return $lang && isset($list[$lang]) ? $list[$lang] : (string) t('All');
	}
}

if (!function_exists('locale')) {
	/**
	 * Translates a string, as Drupal 7's locale() did for t().
	 *
	 * Returns the translation, or the source string when there is none. Drupal 7 also returned the
	 * cache of every string it had looked up when called without a string. Drupal 11 keeps no such
	 * cache, so that call returns an empty list and records a refusal.
	 *
	 * @param string|null $string
	 *   The source string, or null for the cache.
	 * @param string|null $context
	 *   The context of the string.
	 * @param string|null $langcode
	 *   The language code, or null for the current language.
	 *
	 * @return string|array
	 *   The translated string, or an empty list when $string is null.
	 */
	function locale($string = null, $context = null, $langcode = null)
	{
		if (!isset($string)) {
			CompatibilityRecord::note(
				'locale()',
				CompatibilityRecord::REFUSED,
				'the cache of looked-up strings is not kept: Drupal 11 has no per-request string cache',
			);
			return [];
		}
		return (string) \Drupal::translation()->translate(
			$string,
			[],
			[
				'context' => (string) $context,
				'langcode' => $langcode,
			],
		);
	}
}

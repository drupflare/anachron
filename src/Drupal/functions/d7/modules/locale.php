<?php

/**
 * @file
 * Drupal 7 functions from modules/locale.
 */

declare(strict_types=1);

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

<?php

/**
 * @file
 * Drupal 7 functions from includes/iso.
 */

declare(strict_types=1);

use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManager;
use Drupal\Core\Locale\CountryManager;

if (!function_exists('_country_get_predefined_list')) {
	/**
	 * Returns the ISO 3166 country list, as Drupal 7's _country_get_predefined_list() did.
	 *
	 * @return array
	 *   Country names keyed by two-letter code.
	 */
	function _country_get_predefined_list()
	{
		return array_map(fn($name) => (string) $name, CountryManager::getStandardList());
	}
}

if (!function_exists('_locale_get_predefined_list')) {
	/**
	 * Returns the predefined language list, as Drupal 7's _locale_get_predefined_list() did.
	 *
	 * @return array
	 *   Entries keyed by language code: name, native name and direction (0 for left to right, 1 for
	 *   right to left).
	 */
	function _locale_get_predefined_list()
	{
		$list = [];
		foreach (LanguageManager::getStandardLanguageList() as $code => $language) {
			$direction = ($language[2] ?? null) === LanguageInterface::DIRECTION_RTL ? 1 : 0;
			$list[$code] = [$language[0], $language[1] ?? $language[0], $direction];
		}
		return $list;
	}
}

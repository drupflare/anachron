<?php

/**
 * @file
 * Drupal 7 functions from includes/install.core.
 */

declare(strict_types=1);

if (!function_exists('install_find_locales')) {
	/**
	 * Lists the translation files of an install profile, as Drupal 7's install_find_locales() did.
	 *
	 * @param string $profilename
	 *   The install profile name.
	 *
	 * @return array
	 *   Objects with 'name' and 'langcode' keys, starting with English.
	 */
	function install_find_locales($profilename)
	{
		$locales = file_scan_directory('./profiles/' . $profilename . '/translations', '/\.po$/', [
			'recurse' => false,
		]);
		array_unshift($locales, (object) ['name' => 'en']);
		foreach ($locales as $key => $locale) {
			$locales[$key]->langcode = preg_replace('!^(.+\.)?([^\.]+)$!', '\2', $locale->name);
			if (strlen($locales[$key]->langcode) > 12) {
				unset($locales[$key]);
			}
		}
		return $locales;
	}
}

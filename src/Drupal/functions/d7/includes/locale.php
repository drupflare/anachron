<?php

/**
 * @file
 * Drupal 7 functions from includes/locale.
 */

declare(strict_types=1);

use Drupal\Core\Language\LanguageInterface;
use Drupal\language\Entity\ConfigurableLanguage;

if (!function_exists('locale_add_language')) {
	/**
	 * Adds a language, as Drupal 7's locale_add_language() did.
	 *
	 * The language is stored as a configurable language. The prefix and domain go to the URL
	 * negotiation settings, and the default goes to the site configuration.
	 *
	 * A disabled language is not stored, because Drupal 11 has no disabled languages.
	 *
	 * @param string $langcode
	 *   The language code.
	 * @param string|null $name
	 *   The English name, or null to use the predefined list.
	 * @param string|null $native
	 *   The native name. Not stored; Drupal 11 keeps only the English name.
	 * @param int $direction
	 *   The direction: 0 for left to right, 1 for right to left.
	 * @param string $domain
	 *   The domain for the language, or an empty string.
	 * @param string $prefix
	 *   The URL prefix. Defaults to the language code.
	 * @param bool $enabled
	 *   Whether the language is enabled.
	 * @param bool $default
	 *   Whether to make the language the default.
	 *
	 * @throws \RuntimeException
	 *   When the language already exists, as the Drupal 7 insert failed on its primary key.
	 */
	function locale_add_language(
		$langcode,
		$name = null,
		$native = null,
		$direction = 0,
		$domain = '',
		$prefix = '',
		$enabled = true,
		$default = false,
	) {
		if (empty($prefix)) {
			$prefix = $langcode;
		}
		if (!isset($name)) {
			$predefined = _locale_get_predefined_list();
			$name = $predefined[$langcode][0];
			$direction = $predefined[$langcode][2];
		}
		if (\Drupal::entityTypeManager()->getStorage('configurable_language')->load($langcode)) {
			throw new RuntimeException("The language $langcode already exists.");
		}
		if (!$enabled) {
			return;
		}

		$language = ConfigurableLanguage::createFromLangcode($langcode);
		$language->set('label', $name);
		$language->set(
			'direction',
			$direction === 1 ? LanguageInterface::DIRECTION_RTL : LanguageInterface::DIRECTION_LTR,
		);
		$language->save();

		$negotiation = \Drupal::configFactory()->getEditable('language.negotiation');
		$negotiation->set("url.prefixes.$langcode", $prefix);
		if ($domain !== '') {
			$negotiation->set("url.domains.$langcode", $domain);
		}
		$negotiation->save();

		if ($default) {
			\Drupal::configFactory()
				->getEditable('system.site')
				->set('default_langcode', $langcode)
				->save();
		}

		watchdog('locale', 'The %language language (%code) has been created.', [
			'%language' => $name,
			'%code' => $langcode,
		]);
		module_invoke_all('multilingual_settings_changed');
	}
}

if (!function_exists('country_get_list')) {
	/**
	 * Lists every country as code and name, as Drupal 7's country_get_list() did.
	 *
	 * Drupal 11's country manager builds the list and lets modules alter it through
	 * hook_countries_alter(), which is the hook Drupal 7 altered it with.
	 *
	 * @return string[]
	 *   Country names keyed by country code.
	 */
	function country_get_list()
	{
		return array_map('strval', \Drupal::service('country_manager')->getList());
	}
}

<?php

/**
 * @file
 * Drupal 7 functions from includes/language.
 */

declare(strict_types=1);

if (!function_exists('language_negotiation_get_any')) {
	/**
	 * Tells whether a negotiation provider is enabled for a configurable type.
	 *
	 * @param string $provider_id
	 *   The Drupal 7 provider ID.
	 *
	 * @return bool
	 *   True when the provider is enabled for the interface type.
	 */
	function language_negotiation_get_any($provider_id)
	{
		$enabled =
			\Drupal::config('language.types')->get('negotiation.language_interface.enabled') ?? [];
		return !empty($enabled[_anachron_d7_language_method($provider_id)]);
	}
}

if (!function_exists('language_negotiation_set')) {
	/**
	 * Saves the negotiation providers of a language type, as Drupal 7's language_negotiation_set().
	 *
	 * The providers are stored in the language.types configuration in weight order. Providers are
	 * not checked against the list of defined providers.
	 *
	 * @param string $type
	 *   The Drupal 7 language type name.
	 * @param array $language_providers
	 *   Provider settings keyed by provider ID. A 'weight' entry orders them.
	 */
	function language_negotiation_set($type, $language_providers)
	{
		$weights = [];
		foreach ($language_providers as $id => $provider) {
			$weights[$id] = is_numeric($provider)
				? $provider
				: (isset($provider['weight']) && is_numeric($provider['weight'])
					? $provider['weight']
					: 0);
		}
		asort($weights);

		$enabled = [];
		$method_weights = [];
		foreach ($weights as $id => $weight) {
			$method = _anachron_d7_language_method($id);
			$enabled[$method] = true;
			$method_weights[$method] = $weight;
		}
		$name = _anachron_d7_language_type($type);
		\Drupal::configFactory()
			->getEditable('language.types')
			->set("negotiation.$name.enabled", $enabled)
			->set("negotiation.$name.method_weights", $method_weights)
			->save();
	}
}

if (!function_exists('language_url_split_prefix')) {
	/**
	 * Splits a language prefix off a path, as Drupal 7's language_url_split_prefix() did.
	 *
	 * @param string $path
	 *   The internal path.
	 * @param object[] $languages
	 *   The languages, with a 'prefix' property.
	 *
	 * @return array
	 *   The matching language or false, and the remaining path.
	 */
	function language_url_split_prefix($path, $languages)
	{
		$args = empty($path) ? [] : explode('/', $path);
		$prefix = array_shift($args);
		foreach ($languages as $language) {
			if (!empty($language->prefix) && $language->prefix == $prefix) {
				return [$language, implode('/', $args)];
			}
		}
		return [false, $path];
	}
}

if (!function_exists('language_fallback_get_candidates')) {
	/**
	 * Returns the fallback language codes in weight order, as Drupal 7's did.
	 *
	 * @param string $type
	 *   The language type. Not used.
	 *
	 * @return string[]
	 *   The language codes, followed by the undetermined language.
	 */
	function language_fallback_get_candidates($type = 'language_content')
	{
		static $fallback_candidates;
		if (!isset($fallback_candidates)) {
			$candidates = [];
			foreach (language_list('weight') as $languages) {
				foreach ($languages as $language) {
					$candidates[$language->language] = null;
				}
			}
			$fallback_candidates = array_keys($candidates);
			$fallback_candidates[] = LANGUAGE_NONE;
			drupal_alter('language_fallback_candidates', $fallback_candidates);
		}
		return $fallback_candidates;
	}
}

<?php

/**
 * @file
 * Config functions from the Drupal 8 alpha releases that Drupal 11 and Drupal 12 core do not define.
 */

declare(strict_types=1);

if (!function_exists('config')) {
	/**
	 * Returns the editable config object for a name, as Drupal 8 alpha's config() did.
	 */
	function config(string $name)
	{
		return Drupal::configFactory()->getEditable($name);
	}
}

if (!function_exists('config_get_storage_names_with_prefix')) {
	/**
	 * Lists the stored config names that start with a prefix, as Drupal 8 alpha did.
	 */
	function config_get_storage_names_with_prefix(string $prefix = ''): array
	{
		return Drupal::service('config.storage')->listAll($prefix);
	}
}

if (!function_exists('system_config_form')) {
	/**
	 * Returns the settings form with its save button, as Drupal 8 alpha's system_config_form() did.
	 *
	 * The form state is not typed: Drupal 8 and later callers pass a form state object.
	 *
	 * @param array $form
	 *   The form.
	 * @param mixed $form_state
	 *   The form state, unused.
	 *
	 * @return array
	 *   The form from system_settings_form().
	 */
	function system_config_form(array $form, &$form_state)
	{
		return system_settings_form($form);
	}
}

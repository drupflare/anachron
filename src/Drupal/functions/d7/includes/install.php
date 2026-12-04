<?php

/**
 * @file
 * Drupal 7 functions from includes/install.
 */

declare(strict_types=1);

if (!function_exists('st')) {
	/**
	 * Translates a string during installation, as Drupal 7's st() did.
	 *
	 * The install-profile .po lookup is not applied. Drupal 11 translates through t().
	 *
	 * @param string $string
	 *   The string to translate.
	 * @param array $args
	 *   Placeholder replacements.
	 * @param array $options
	 *   Translation options.
	 *
	 * @return \Drupal\Core\StringTranslation\TranslatableMarkup
	 *   The translated string.
	 */
	function st($string, array $args = [], array $options = [])
	{
		return t($string, $args, $options);
	}
}

if (!function_exists('drupal_uninstall_modules')) {
	/**
	 * Uninstalls modules, and their dependents if asked, as Drupal 7's drupal_uninstall_modules() did.
	 *
	 * Drupal 7 dropped modules that were unknown or already uninstalled before it started. That
	 * filter is left to ModuleInstaller::uninstall().
	 *
	 * @param string[] $module_list
	 *   Module machine names.
	 * @param bool $uninstall_dependents
	 *   Whether to uninstall modules that depend on the listed ones.
	 */
	function drupal_uninstall_modules($module_list = [], $uninstall_dependents = true)
	{
		Drupal::service('module_installer')->uninstall($module_list, $uninstall_dependents);
	}
}

if (!function_exists('drupal_set_installed_schema_version')) {
	/**
	 * Stores the installed schema version of a module, as Drupal 7's drupal_set_installed_schema_version() did.
	 *
	 * @param string $module
	 *   The module name.
	 * @param int $version
	 *   The schema version.
	 */
	function drupal_set_installed_schema_version($module, $version)
	{
		\Drupal::service('update.update_hook_registry')->setInstalledVersion(
			(string) $module,
			(int) $version,
		);
	}
}

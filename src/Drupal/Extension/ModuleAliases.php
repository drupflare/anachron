<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Machine names for Drupal 7 modules whose names Drupal 11 core also uses.
 *
 * A module in TABLE that was delivered under its alias resolves to that alias while the alias is
 * installed. Its functions that collide with core are renamed at ingest, so the module handler
 * finds them under the new name. Its implementations that did not collide keep their Drupal 7
 * names and are found by keptImplementation(), which accepts only a function declared inside the
 * module's directory. With the alias not installed, the Drupal 7 name keeps meaning core's module.
 */
final class ModuleAliases
{
	/**
	 * Drupal 7 machine name to the machine name the renamed module takes.
	 */
	public const TABLE = [
		'link' => 'anachron_link',
		'media' => 'anachron_media',
		'migrate' => 'anachron_migrate',
		'views' => 'anachron_views',
		'views_ui' => 'anachron_views_ui',
	];

	/**
	 * Functions whose string arguments name a hook, so a string passed to them is never renamed.
	 */
	public const DISPATCHERS = [
		'drupal_alter',
		'module_hook',
		'module_implements',
		'module_invoke',
		'module_invoke_all',
	];

	/**
	 * Tells whether any alias module is installed.
	 */
	public static function enabled(): bool
	{
		foreach (self::TABLE as $alias) {
			if (self::installed($alias)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Gives the machine name of a module on Drupal 11: the alias, when the alias is installed.
	 *
	 * @param string $name
	 *   The Drupal 7 machine name.
	 */
	public static function resolve(string $name): string
	{
		$alias = self::TABLE[$name] ?? null;
		return $alias !== null && self::installed($alias) ? $alias : $name;
	}

	/**
	 * Tells whether a module is in the module list, or in the list a container is being built from.
	 *
	 * @param string $module
	 *   The machine name on Drupal 11.
	 */
	private static function installed(string $module): bool
	{
		if (!\Drupal::hasContainer()) {
			return BuildModules::has($module) ?? false;
		}
		return \Drupal::moduleHandler()->moduleExists($module);
	}

	/**
	 * Gives the renamed name of a Drupal 7 function, or null when the rename did not move it.
	 *
	 * Ingest renames every function of an aliased module with the alias, so a loader named in a
	 * menu path (views_ui_cache_load) exists only as anachron_views_ui_cache_load.
	 *
	 * @param string $function
	 *   The Drupal 7 function name.
	 */
	public static function renamedFunction(string $function): ?string
	{
		foreach (self::TABLE as $d7 => $alias) {
			if (!str_starts_with($function, $d7 . '_') || !self::installed($alias)) {
				continue;
			}
			$renamed = $alias . substr($function, strlen($d7));
			if (function_exists($renamed)) {
				return $renamed;
			}
		}
		return null;
	}

	/**
	 * Gives a hook implementation of an aliased module, under its Drupal 7 name or its alias.
	 *
	 * Core attributes a renamed function to the module whose name is a prefix of the alias: with
	 * anachron_views_ui, anachron_views_ui_menu() is listed under anachron_views as hook ui_menu.
	 *
	 * @param string $d7Module
	 *   The Drupal 7 machine name of the module.
	 * @param string $alias
	 *   The machine name the module takes on Drupal 11.
	 * @param string $hook
	 *   The hook name.
	 * @param string $directory
	 *   The module's directory, absolute.
	 */
	public static function aliasedImplementation(
		string $d7Module,
		string $alias,
		string $hook,
		string $directory,
	): ?string {
		return self::keptImplementation($d7Module, $hook, $directory) ??
			self::keptImplementation($alias, $hook, $directory);
	}

	/**
	 * Gives a Drupal 7 hook implementation that a module kept under its own name.
	 *
	 * Returns null when no such function exists, or when the function is declared outside the
	 * module's directory. Core's function of the same name is then never called.
	 *
	 * @param string $d7Module
	 *   The Drupal 7 machine name of the module.
	 * @param string $hook
	 *   The hook name.
	 * @param string $directory
	 *   The module's directory, absolute.
	 *
	 * @return string|null
	 *   The function name, or null.
	 */
	public static function keptImplementation(
		string $d7Module,
		string $hook,
		string $directory,
	): ?string {
		$function = $d7Module . '_' . $hook;
		if (!function_exists($function)) {
			return null;
		}
		$file = (new \ReflectionFunction($function))->getFileName();
		$real = realpath($directory);
		if ($file === false || $real === false || !str_starts_with($file, $real . '/')) {
			return null;
		}
		return $function;
	}
}

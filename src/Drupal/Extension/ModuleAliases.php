<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupflare\Anachron\Drupal\Switches;

/**
 * Machine names for Drupal 7 modules whose names Drupal 11 core also uses.
 *
 * With the rename switch on, a module in TABLE is delivered under its new name. Its functions that
 * collide with core are renamed at ingest, so the module handler finds them under the new name.
 * Its implementations that did not collide keep their Drupal 7 names and are found by
 * keptImplementation(), which accepts only a function declared inside the module's directory.
 */
final class ModuleAliases
{
	/**
	 * Drupal 7 machine name to the machine name the renamed module takes.
	 */
	public const TABLE = [
		'link' => 'anachron_link',
		'media' => 'anachron_media',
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
	 * Tells whether the rename switch is on.
	 */
	public static function enabled(): bool
	{
		return Switches::on(Switches::RENAME_CORE_COLLISIONS);
	}

	/**
	 * Gives the machine name of a module on Drupal 11, which is the alias when the switch is on.
	 *
	 * @param string $name
	 *   The Drupal 7 machine name.
	 */
	public static function resolve(string $name): string
	{
		return self::enabled() ? self::TABLE[$name] ?? $name : $name;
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

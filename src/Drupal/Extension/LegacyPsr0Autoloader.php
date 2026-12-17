<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal;
use Throwable;

/**
 * Loads Drupal 7 classes kept under a module's lib/Drupal/<module>/ directory.
 *
 * Drupal 11 maps a module's namespace to src/ only, so a PSR-0 class in lib/ is not found by the
 * module's psr-4 entry. The loader runs last, after every earlier loader has missed the class.
 */
final class LegacyPsr0Autoloader
{
	private static bool $registered = false;

	/**
	 * @var array<string, true>
	 */
	private static array $loading = [];

	public static function register(): void
	{
		if (self::$registered) {
			return;
		}
		self::$registered = true;
		spl_autoload_register(self::load(...));
	}

	public static function load(string $class): void
	{
		if (isset(self::$loading[$class]) || !Drupal::hasContainer()) {
			return;
		}
		$parts = explode('\\', $class, 3);
		if (count($parts) !== 3 || $parts[0] !== 'Drupal') {
			return;
		}
		[, $module, $rest] = $parts;

		self::$loading[$class] = true;
		try {
			$modules = Drupal::moduleHandler();
			if (!$modules->moduleExists($module)) {
				return;
			}
			$path = Drupal::root() . '/' . $modules->getModule($module)->getPath();
			$file = $path . '/lib/Drupal/' . $module . '/' . str_replace('\\', '/', $rest) . '.php';
			if (is_file($file)) {
				require $file;
			}
		} catch (Throwable) {
			return;
		} finally {
			unset(self::$loading[$class]);
		}
	}
}

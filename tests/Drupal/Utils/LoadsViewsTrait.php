<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Utils;

trait LoadsViewsTrait
{
	/**
	 * Lets a unit test name the Views classes, which a kernel registers only for an enabled module.
	 */
	private static function loadViews(): void
	{
		static $registered = false;
		if ($registered) {
			return;
		}
		$registered = true;
		$source = dirname(__DIR__, 3) . '/vendor/drupal/core/modules/views/src/';
		spl_autoload_register(static function (string $class) use ($source): void {
			if (str_starts_with($class, 'Drupal\\views\\')) {
				$file = $source . str_replace('\\', '/', substr($class, 13)) . '.php';
				if (is_file($file)) {
					require_once $file;
				}
			}
		});
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupflare\Anachron\Drupal\LegacyGlobals;

/**
 * Calls `hook_system_info_alter()` with a file argument every implementation can read.
 *
 * Drupal 7 passed the `{system}` row as an object and Drupal 11 passes an `Extension`, which has no
 * public `name`. A {@see LegacyExtension} is both. Other `{system}` columns (`status`, `weight`,
 * `schema_version`) are not set on it.
 */
final class LegacySystemInfoAlter
{
	/**
	 * Runs the alter for one extension.
	 *
	 * @param \Drupal\Core\Extension\ModuleHandlerInterface $handler
	 *   The handler that finds the implementations.
	 * @param array<string, mixed> $info
	 *   The extension's info, edited in place.
	 * @param \Drupal\Core\Extension\Extension $extension
	 *   The extension the info belongs to.
	 * @param string $type
	 *   `module`, `theme` or `profile`.
	 */
	public static function run(
		ModuleHandlerInterface $handler,
		array &$info,
		Extension $extension,
		string $type,
	): void {
		LegacyGlobals::ensure();
		$handler->invokeAllWith('system_info_alter', function (callable $hook) use (
			&$info,
			$extension,
			$type,
		) {
			$hook($info, LegacyExtension::of($extension, $info), $type);
		});
	}
}

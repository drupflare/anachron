<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupflare\Anachron\Drupal\LegacyGlobals;

/**
 * Calls `hook_system_info_alter()` with the file argument each implementation was written for.
 *
 * Drupal 7 passed the `{system}` row as an object: `$file->name`, `$file->type`, `$file->uri`,
 * `$file->filename` and `$file->info`. Drupal 11 passes an `Extension`, which has no public
 * `name`. An implementation whose second parameter is typed `Extension` gets core's object; any
 * other gets the Drupal 7 object. Other `{system}` columns (`status`, `weight`, `schema_version`)
 * are not set on it.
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
			$hook(
				$info,
				self::wantsExtension($hook) ? $extension : self::file($extension, $info, $type),
				$type,
			);
		});
	}

	/**
	 * Builds the Drupal 7 object for an extension.
	 *
	 * @param array<string, mixed> $info
	 *   The info array so far.
	 */
	public static function file(Extension $extension, array $info, string $type): \stdClass
	{
		$file = new \stdClass();
		$file->name = $extension->getName();
		$file->type = $type;
		$file->uri = $extension->getExtensionPathname();
		$file->filename = $extension->getExtensionPathname();
		$file->info = $info;
		return $file;
	}

	private static function wantsExtension(callable $hook): bool
	{
		$parameter =
			(new \ReflectionFunction(\Closure::fromCallable($hook)))->getParameters()[1] ?? null;
		$type = $parameter?->getType();
		return $type instanceof \ReflectionNamedType &&
			is_a($type->getName(), Extension::class, true);
	}
}

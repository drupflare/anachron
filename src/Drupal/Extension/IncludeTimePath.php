<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Finds an extension's path while its own file is being included and no container exists yet.
 *
 * Drupal 7 modules start with `require_once drupal_get_path('module', 'x') . '/x.inc';`. Drupal 11
 * includes procedural module files while it compiles a container, before `\Drupal` holds one, so the
 * path resolver service is out of reach. The file being included is on the call stack, and its
 * directory is the answer.
 */
final class IncludeTimePath
{
	/**
	 * File extensions an extension's main file can have.
	 */
	private const EXTENSIONS = ['module', 'install', 'inc', 'theme', 'profile', 'engine'];

	/**
	 * Looks for the extension's file among the frames of a backtrace.
	 *
	 * @param string $name
	 *   The extension machine name.
	 * @param array<int, array<string, mixed>> $trace
	 *   Frames as `debug_backtrace()` returns them.
	 * @param string $root
	 *   The application root the answer is relative to.
	 *
	 * @return string|null
	 *   The directory relative to the root, or null when no frame belongs to the extension.
	 */
	public static function find(string $name, array $trace, string $root): ?string
	{
		$root = rtrim($root, '/');
		foreach ($trace as $frame) {
			$file = $frame['file'] ?? null;
			if (!is_string($file) || !str_starts_with(basename($file), "$name.")) {
				continue;
			}
			if (!in_array(pathinfo($file, PATHINFO_EXTENSION), self::EXTENSIONS, true)) {
				continue;
			}
			$dir = dirname($file);
			if ($dir === $root) {
				return '';
			}
			return str_starts_with($dir, "$root/") ? substr($dir, strlen($root) + 1) : null;
		}
		return null;
	}
}

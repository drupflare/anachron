<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Finds the delivered copy of a module that the Drupal 11 pack also carries.
 *
 * A delivered module lands in `modules/custom/NAME`, and the pack keeps its own copy of a few
 * names in `modules/contrib/NAME`. Core's scan has no rule for two same-named modules under one
 * root, so it can pick either. The delivered copy is the one the site asked for.
 *
 * The delivered names are listed once per process and root, and again on `refresh()`. A path
 * lookup runs thousands of times in a request, and on a lazily mounted file system a stat of a
 * missing file is not free.
 */
final class DeliveredModules
{
	/**
	 * The directories under modules/custom per root, and whether each holds an info file.
	 *
	 * An entry is null until a pack copy of the same name makes the answer matter, so a refresh
	 * lists one directory and stats nothing.
	 *
	 * @var array<string, array<string, bool|null>>
	 */
	private static array $names = [];

	/**
	 * Reads the delivered names again.
	 *
	 * @param string $root
	 *   The Drupal root.
	 *
	 * @return bool
	 *   True when the names differ from the last read, or when there was none.
	 */
	public static function refresh(string $root): bool
	{
		$names = [];
		foreach (@scandir("$root/modules/custom") ?: [] as $entry) {
			if ($entry[0] !== '.') {
				$names[$entry] = null;
			}
		}
		$changed =
			array_keys(self::$names[$root] ?? []) !== array_keys($names) ||
			!isset(self::$names[$root]);
		self::$names[$root] = $names;
		return $changed;
	}

	/**
	 * Returns the delivered copy's info file when a pack copy would otherwise be used.
	 *
	 * @param string $root
	 *   The Drupal root.
	 * @param string $name
	 *   The module name.
	 * @param string $pathname
	 *   The root-relative info file path core found.
	 *
	 * @return string|null
	 *   The root-relative info file path of the delivered copy, or null to keep the path.
	 */
	public static function twin(string $root, string $name, string $pathname): ?string
	{
		if (!str_starts_with($pathname, 'modules/contrib/')) {
			return null;
		}
		if (!isset(self::$names[$root])) {
			self::refresh($root);
		}
		if (!array_key_exists($name, self::$names[$root])) {
			return null;
		}
		$twin = "modules/custom/$name/$name.info.yml";
		self::$names[$root][$name] ??= is_file("$root/$twin");
		return self::$names[$root][$name] ? $twin : null;
	}

	/**
	 * Points each module of the container's list at its delivered copy.
	 *
	 * @param array<string, array<string, mixed>> $modules
	 *   The `container.modules` parameter.
	 * @param string $root
	 *   The Drupal root.
	 *
	 * @return array<string, array<string, mixed>>
	 *   The same list, with `pathname` changed where a delivered copy exists.
	 */
	public static function prefer(array $modules, string $root): array
	{
		self::refresh($root);
		foreach ($modules as $name => $module) {
			$twin = is_string($module['pathname'] ?? null)
				? self::twin($root, (string) $name, $module['pathname'])
				: null;
			if ($twin !== null) {
				$modules[$name]['pathname'] = $twin;
			}
		}
		return $modules;
	}
}

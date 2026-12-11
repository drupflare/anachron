<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Names the install profile Drupal 7 code should see.
 *
 * A site baked from a stock install reports `standard`, while the profile a legacy codebase ships
 * sits under `profiles/` and is what `libraries_get_libraries()` and `drupal_get_path('profile')`
 * need to find.
 */
final class LegacyProfile
{
	/**
	 * Picks the delivered profile when exactly one profile outside core is present.
	 *
	 * @param string $installed
	 *   The install profile Drupal 11 reports.
	 * @param array<string, string> $paths
	 *   Every discovered profile name mapped to its path.
	 */
	public static function pick(string $installed, array $paths): string
	{
		$delivered = [];
		foreach ($paths as $name => $path) {
			if (str_starts_with(ltrim($path, './'), 'profiles/')) {
				$delivered[] = (string) $name;
			}
		}
		if (count($delivered) !== 1) {
			return $installed;
		}
		$only = $delivered[0];
		return isset($paths[$installed]) && str_starts_with($paths[$installed], 'profiles/')
			? $installed
			: $only;
	}

	/**
	 * Reads the discovered profiles and picks one.
	 */
	public static function current(string $installed): string
	{
		if (!\Drupal::hasContainer() || !\Drupal::getContainer()->has('extension.list.profile')) {
			return $installed;
		}
		try {
			$paths = [];
			foreach (\Drupal::service('extension.list.profile')->getList() as $name => $extension) {
				$paths[(string) $name] = $extension->getPath();
			}
			return self::pick($installed, $paths);
		} catch (\Throwable) {
			return $installed;
		}
	}
}

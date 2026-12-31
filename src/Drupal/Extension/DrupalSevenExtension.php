<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Tells Drupal 7 extensions from later ones by the info file they ship.
 */
final class DrupalSevenExtension
{
	/**
	 * Whether the extension holding a file is a Drupal 7 one.
	 *
	 * The nearest directory with an info file decides: a `.info.yml` is Drupal 8 or later, and a
	 * `.info` alone is Drupal 7. A file under no extension is not Drupal 7.
	 *
	 * @param string $file
	 *   The path of a file, such as the one that declares a hook.
	 */
	public static function owns(string $file): bool
	{
		for ($dir = dirname($file); $dir !== dirname($dir); $dir = dirname($dir)) {
			if (glob("$dir/*.info.yml")) {
				return false;
			}
			if (glob("$dir/*.info")) {
				return true;
			}
		}
		return false;
	}
}

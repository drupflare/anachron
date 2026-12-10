<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Extension\ExtensionDiscovery;

/**
 * Extension discovery that can forget the directory listings core keeps for the process.
 *
 * Core assumes the files under the root do not change while a process runs. A module delivered
 * into a running site does, so a scan made before the delivery hides it from every later scan.
 */
final class LegacyExtensionDiscovery extends ExtensionDiscovery
{
	/**
	 * Drops the cached listings of a root, so the next scan reads the directories again.
	 *
	 * @param string $root
	 *   The Drupal root.
	 */
	public static function forget(string $root): void
	{
		unset(static::$files[$root]);
	}
}

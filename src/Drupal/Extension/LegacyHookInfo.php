<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Gives a legacy `hook_hook_info` answer the shape Drupal 11 indexes.
 */
final class LegacyHookInfo
{
	/**
	 * Makes every entry an array with a string `group`.
	 *
	 * @param mixed $info
	 *   What the implementation returned.
	 *
	 * @return array<string, array<mixed>>
	 *   An entry that was not an array, or had no string group, gets the empty group, which
	 *   Drupal 11 reads as no include file.
	 */
	public static function normalise(mixed $info): array
	{
		if (!is_array($info)) {
			return [];
		}
		$out = [];
		foreach ($info as $hook => $entry) {
			$entry = is_array($entry) ? $entry : [];
			$entry['group'] =
				isset($entry['group']) && is_string($entry['group']) ? $entry['group'] : '';
			$out[(string) $hook] = $entry;
		}
		return $out;
	}
}

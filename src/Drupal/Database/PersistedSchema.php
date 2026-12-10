<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal\Core\Extension\Extension;

/**
 * Keeps the full drupal_get_schema() result in key_value, which a cache clear does not empty.
 *
 * A stored copy is used only while the signature of its inputs matches: the module list, and each
 * .install file's path, size and mtime.
 */
final class PersistedSchema
{
	private const COLLECTION = 'anachron.schema';

	private const KEY = 'drupal_get_schema';

	/**
	 * Fingerprints the module list and its .install files, using stat only.
	 *
	 * @param array<string, Extension> $modules
	 *   The module list, in load order.
	 * @param string $root
	 *   The site root the module paths are relative to.
	 *
	 * @return string|null
	 *   The signature, or null when a .install file cannot be stat'ed.
	 */
	public static function signature(array $modules, string $root): ?string
	{
		$parts = [];
		foreach ($modules as $name => $module) {
			$install = $root . '/' . $module->getPath() . "/$name.install";
			if (!is_file($install)) {
				$parts[] = [$name];
				continue;
			}
			$stat = @stat($install);
			if ($stat === false) {
				return null;
			}
			$parts[] = [$name, $install, $stat['size'], $stat['mtime']];
		}
		return hash('sha256', serialize($parts));
	}

	/**
	 * Reads the stored copy when its signature matches.
	 *
	 * @param string $signature
	 *   The signature of the current inputs.
	 *
	 * @return array<string, array<string, mixed>>|null
	 *   The stored schema, or null when none matches.
	 */
	public static function load(string $signature): ?array
	{
		$stored = \Drupal::keyValue(self::COLLECTION)->get(self::KEY);
		if (!is_array($stored) || ($stored['signature'] ?? null) !== $signature) {
			return null;
		}
		return $stored['schema'];
	}

	/**
	 * Replaces the one stored copy.
	 *
	 * @param string $signature
	 *   The signature of the inputs the schema was computed from.
	 * @param array<string, array<string, mixed>> $schema
	 *   The full schema.
	 */
	public static function save(string $signature, array $schema): void
	{
		\Drupal::keyValue(self::COLLECTION)->set(self::KEY, [
			'signature' => $signature,
			'schema' => $schema,
		]);
	}
}

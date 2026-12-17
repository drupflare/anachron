<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal\Core\Extension\Extension;
use Drupflare\Anachron\Php\PhaseTrace;

/**
 * Keeps the full drupal_get_schema() result in key_value, which a cache clear does not empty.
 *
 * A stored copy is used only while the signature of its inputs matches: the module list, and each
 * .install file's path and size. The mtime is left out because a file mounted again on each boot
 * gets a new one.
 */
final class PersistedSchema
{
	/**
	 * Changes when the schema is altered in a new way, so a stored copy built before it is not read.
	 */
	private const VERSION = 2;

	private const COLLECTION = 'anachron.schema';

	private const KEY = 'drupal_get_schema';

	public const CORE_TABLES_KEY = 'core_tables';

	/**
	 * A Durable Object row holds at most 2,199,995 bytes, so a stored copy is split well under that.
	 */
	private const CHUNK_BYTES = 800000;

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
			$parts[] = [$name, $install, $stat['size']];
		}
		return hash('sha256', serialize([self::VERSION, $parts]));
	}

	/**
	 * Reads the stored copy when its signature matches.
	 *
	 * @param string $signature
	 *   The signature of the current inputs.
	 * @param string $key
	 *   Which stored copy to read.
	 *
	 * @return array<string, array<string, mixed>>|null
	 *   The stored schema, or null when none matches.
	 */
	public static function load(string $signature, string $key = self::KEY): ?array
	{
		$store = \Drupal::keyValue(self::COLLECTION);
		$stored = $store->get($key);
		if (!is_array($stored) || !isset($stored['chunks'])) {
			PhaseTrace::note("persisted $key: none stored");
			return null;
		}
		if (($stored['signature'] ?? null) !== $signature) {
			PhaseTrace::note("persisted $key: signature differs");
			return null;
		}
		$names = [];
		for ($i = 0; $i < (int) $stored['chunks']; $i++) {
			$names[] = "$key.$i";
		}
		$parts = $store->getMultiple($names);
		if (count($parts) !== count($names)) {
			PhaseTrace::note("persisted $key: a chunk is missing");
			return null;
		}
		$blob = '';
		foreach ($names as $name) {
			$blob .= $parts[$name];
		}
		$blob = base64_decode($blob, true);
		$data =
			$blob !== false && function_exists('gzuncompress') && $stored['packed']
				? @gzuncompress($blob)
				: $blob;
		$schema = is_string($data) ? @unserialize($data, ['allowed_classes' => false]) : false;
		if (!is_array($schema)) {
			PhaseTrace::note("persisted $key: unreadable");
			return null;
		}
		PhaseTrace::note("persisted $key: hit");
		return $schema;
	}

	/**
	 * Replaces the one stored copy.
	 *
	 * @param string $signature
	 *   The signature of the inputs the schema was computed from.
	 * @param array<string, array<string, mixed>> $schema
	 *   The full schema.
	 * @param string $key
	 *   Which stored copy to replace.
	 */
	public static function save(string $signature, array $schema, string $key = self::KEY): void
	{
		$packed = function_exists('gzcompress');
		$blob = serialize($schema);
		if ($packed) {
			$blob = gzcompress($blob, 6);
		}
		$blob = base64_encode((string) $blob);
		$chunks = str_split($blob, self::CHUNK_BYTES);
		PhaseTrace::note(
			"persisted $key: saving " .
				count($schema) .
				' entries, ' .
				strlen((string) $blob) .
				' bytes in ' .
				count($chunks) .
				' rows',
		);
		$store = \Drupal::keyValue(self::COLLECTION);
		foreach ($chunks as $i => $chunk) {
			$store->set("$key.$i", $chunk);
		}
		$store->set($key, [
			'signature' => $signature,
			'chunks' => count($chunks),
			'packed' => $packed,
		]);
		PhaseTrace::note("persisted $key: saved");
	}
}

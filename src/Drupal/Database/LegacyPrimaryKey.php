<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupflare\Anachron\Drupal\DB;

/**
 * Rewrites the keys of a Drupal 7 table whose serial column is not its primary key, for SQLite.
 *
 * Drupal 11's SQLite driver emits the serial as `INTEGER PRIMARY KEY AUTOINCREMENT` and then a
 * second PRIMARY KEY clause for the declared key, which SQLite refuses. The serial becomes the
 * primary key and the declared key a unique key, so the declared columns stay unique.
 */
final class LegacyPrimaryKey
{
	/**
	 * Returns the schema with the keys of each serial table rewritten, on SQLite only.
	 *
	 * @param array<string, mixed> $tables
	 *   A module's schema, keyed by table name.
	 *
	 * @return array<string, mixed>
	 *   The schema, with the rewritten keys.
	 */
	public static function forSqlite(array $tables): array
	{
		if (DB::get()->driver() !== 'sqlite') {
			return $tables;
		}
		foreach ($tables as $name => $table) {
			$serial = is_array($table) ? self::serialField($table) : null;
			if ($serial === null) {
				continue;
			}
			$key = $table['primary key'] ?? [];
			if ($key === [] || $key === [$serial]) {
				continue;
			}
			$tables[$name]['primary key'] = [$serial];
			$tables[$name]['unique keys'] =
				['legacy_primary' => $key] + ($table['unique keys'] ?? []);
		}
		return $tables;
	}

	/**
	 * Returns the name of the serial field of a table, or null when it has none.
	 *
	 * @param array<string, mixed> $table
	 *   One table definition.
	 *
	 * @return string|null
	 *   The field name.
	 */
	private static function serialField(array $table): ?string
	{
		if (!is_array($table['fields'] ?? null)) {
			return null;
		}
		foreach ($table['fields'] as $field => $spec) {
			if (is_array($spec) && ($spec['type'] ?? null) === 'serial') {
				return (string) $field;
			}
		}
		return null;
	}
}

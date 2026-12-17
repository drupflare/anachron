<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Cache;

/**
 * Adds the columns of Drupal 11's database cache backend to Drupal 7 shaped cache tables.
 */
final class LegacyCacheSchema
{
	/**
	 * The columns that mark a table as a Drupal 7 cache table.
	 */
	private const D7_CACHE_FIELDS = ['cid', 'data', 'expire', 'created', 'serialized'];

	/**
	 * Adds `tags` and `checksum` to each cache table in a module's schema that lacks them.
	 *
	 * @param array<string, mixed> $tables
	 *   The module's schema, keyed by table name.
	 *
	 * @return array<string, mixed>
	 *   The schema with the columns added.
	 */
	public static function withBackendColumns(array $tables): array
	{
		foreach ($tables as $name => $table) {
			$fields = is_array($table) ? $table['fields'] ?? null : null;
			if (
				!is_array($fields) ||
				isset($fields['tags']) ||
				array_diff(self::D7_CACHE_FIELDS, array_keys($fields)) !== []
			) {
				continue;
			}
			$tables[$name]['fields']['tags'] = [
				'description' => 'Space-separated list of cache tags for this entry.',
				'type' => 'text',
				'size' => 'big',
				'not null' => false,
			];
			$tables[$name]['fields']['checksum'] = [
				'description' => 'The tag invalidation checksum when this entry was saved.',
				'type' => 'varchar_ascii',
				'length' => 255,
				'not null' => true,
			];
		}
		return $tables;
	}
}

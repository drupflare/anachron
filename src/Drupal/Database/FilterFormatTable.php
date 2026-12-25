<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal;
use Drupal\Core\Database\Connection;
use Drupal\filter\Entity\FilterFormat;

/**
 * The Drupal 7 filter_format table, kept in step with the filter_format config entities.
 *
 * Drupal 11 keeps text formats as config entities, so a legacy query that names the table fails
 * with "no such table". It holds one row per format; a write by legacy code is lost at the next
 * sync.
 */
final class FilterFormatTable
{
	public const TABLE = 'filter_format';

	/**
	 * Tells whether a table name is the text format table.
	 */
	public static function handles(string $table): bool
	{
		return $table === self::TABLE;
	}

	/**
	 * Tells whether a query names the text format table in braces.
	 */
	public static function mentions(string $query): bool
	{
		return str_contains($query, '{' . self::TABLE . '}');
	}

	/**
	 * Creates the table when missing and writes the current formats into it.
	 */
	public static function sync(Connection $db): void
	{
		if (!$db->schema()->tableExists(self::TABLE)) {
			$db->schema()->createTable(self::TABLE, [
				'description' => 'Stores text formats.',
				'fields' => [
					'format' => ['type' => 'varchar', 'length' => 255, 'not null' => true],
					'name' => [
						'type' => 'varchar',
						'length' => 255,
						'not null' => true,
						'default' => '',
					],
					'cache' => [
						'type' => 'int',
						'size' => 'tiny',
						'not null' => true,
						'default' => 1,
					],
					'status' => [
						'type' => 'int',
						'size' => 'tiny',
						'not null' => true,
						'default' => 1,
					],
					'weight' => ['type' => 'int', 'not null' => true, 'default' => 0],
				],
				'primary key' => ['format'],
			]);
		}
		if (!Drupal::moduleHandler()->moduleExists('filter')) {
			return;
		}
		// a handful of rows, so they are merged on every query and no stamp is kept
		$formats = FilterFormat::loadMultiple();
		foreach ($formats as $format) {
			$db->merge(self::TABLE)
				->key('format', $format->id())
				->fields([
					'name' => (string) $format->label(),
					'cache' => 1,
					'status' => (int) $format->status(),
					'weight' => (int) $format->get('weight'),
				])
				->execute();
		}
		$delete = $db->delete(self::TABLE);
		if ($formats !== []) {
			$delete->condition('format', array_keys($formats), 'NOT IN');
		}
		$delete->execute();
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal;
use Drupal\Core\Database\Connection;
use Drupal\node\Entity\NodeType;

/**
 * The Drupal 7 node_type table, kept in step with the node_type config entities.
 *
 * Drupal 11 keeps content types as config entities, so a legacy query that names the table fails
 * with "no such table". It holds one row per type; a write by legacy code is lost at the next sync.
 */
final class NodeTypeTable
{
	public const TABLE = 'node_type';

	/**
	 * Tells whether a table name is the content type table.
	 */
	public static function handles(string $table): bool
	{
		return $table === self::TABLE;
	}

	/**
	 * Tells whether a query names the content type table in braces.
	 */
	public static function mentions(string $query): bool
	{
		return str_contains($query, '{' . self::TABLE . '}');
	}

	/**
	 * Creates the table when missing and writes the current types into it.
	 */
	public static function sync(Connection $db): void
	{
		if (!$db->schema()->tableExists(self::TABLE)) {
			$text = ['type' => 'varchar', 'length' => 255, 'not null' => true, 'default' => ''];
			$long = ['type' => 'text', 'not null' => false, 'size' => 'medium'];
			$flag = ['type' => 'int', 'size' => 'tiny', 'not null' => true, 'default' => 0];
			$db->schema()->createTable(self::TABLE, [
				'description' => 'Stores information about all defined node types.',
				'fields' => [
					'type' => ['type' => 'varchar', 'length' => 32, 'not null' => true],
					'name' => $text,
					'base' => $text,
					'module' => $text,
					'description' => $long,
					'help' => $long,
					'has_title' => $flag,
					'title_label' => $text,
					'custom' => $flag,
					'modified' => $flag,
					'locked' => $flag,
					'disabled' => $flag,
					'orig_type' => $text,
				],
				'primary key' => ['type'],
			]);
		}
		if (!Drupal::moduleHandler()->moduleExists('node')) {
			return;
		}
		// a handful of rows, so they are merged on every query and no stamp is kept
		$types = NodeType::loadMultiple();
		foreach ($types as $type) {
			$db->merge(self::TABLE)
				->key('type', $type->id())
				->fields([
					'name' => (string) $type->label(),
					'base' => 'node_content',
					'module' => 'node',
					'description' => (string) $type->getDescription(),
					'help' => (string) $type->getHelp(),
					'has_title' => 1,
					'title_label' => 'Title',
					'custom' => 1,
					'orig_type' => (string) $type->id(),
				])
				->execute();
		}
		$delete = $db->delete(self::TABLE);
		if ($types !== []) {
			$delete->condition('type', array_keys($types), 'NOT IN');
		}
		$delete->execute();
	}
}

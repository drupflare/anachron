<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal;
use Drupal\Core\Database\Connection;
use Drupal\system\Entity\Action;

/**
 * The Drupal 7 actions table, kept in step with the action config entities.
 *
 * Drupal 11 keeps configured actions as config entities, so a legacy query that names the table
 * fails with "no such table". Drupal 7 stored a configured action's settings serialized in
 * `parameters`; an action with none has an empty string there.
 */
final class ActionsTable
{
	public const TABLE = 'actions';

	/**
	 * Tells whether a table name is the actions table.
	 */
	public static function handles(string $table): bool
	{
		return $table === self::TABLE;
	}

	/**
	 * Tells whether a query names the actions table in braces.
	 */
	public static function mentions(string $query): bool
	{
		return str_contains($query, '{' . self::TABLE . '}');
	}

	/**
	 * Creates the table when missing and writes the current actions into it.
	 */
	public static function sync(Connection $db): void
	{
		if (!$db->schema()->tableExists(self::TABLE)) {
			$text = ['type' => 'varchar', 'length' => 255, 'not null' => true, 'default' => ''];
			$db->schema()->createTable(self::TABLE, [
				'description' => 'Stores action information.',
				'fields' => [
					'aid' => $text,
					'type' => $text,
					'callback' => $text,
					'parameters' => ['type' => 'blob', 'not null' => false, 'size' => 'big'],
					'label' => $text,
				],
				'primary key' => ['aid'],
			]);
		}
		if (!Drupal::hasContainer() || !Drupal::entityTypeManager()->hasDefinition('action')) {
			return;
		}
		// a handful of rows, so they are merged on every query and no stamp is kept
		$actions = Action::loadMultiple();
		foreach ($actions as $action) {
			$configuration = $action->get('configuration');
			$db->merge(self::TABLE)
				->key('aid', $action->id())
				->fields([
					'type' => (string) $action->getType(),
					'callback' => (string) $action->getPlugin()->getPluginId(),
					'parameters' => $configuration ? serialize($configuration) : '',
					'label' => (string) $action->label(),
				])
				->execute();
		}
		$delete = $db->delete(self::TABLE);
		if ($actions !== []) {
			$delete->condition('aid', array_keys($actions), 'NOT IN');
		}
		$delete->execute();
	}
}

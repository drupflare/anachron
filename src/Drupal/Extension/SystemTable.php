<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Database\Connection;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * A Drupal 7 `{system}` table for legacy code, kept in step with the `core.extension` config.
 *
 * Drupal 11 keeps the installed extensions and their weights in config and has no such
 * table. Legacy modules write module weights to it from `hook_install()` and read the
 * extension list from it. Rows come from the discovered extensions; a weight written to a row
 * is applied to config, which is what orders hooks in Drupal 11. Writes to other columns, and
 * inserted or deleted rows, never reach config: enabling and disabling belongs to the
 * module installer, and the rows are rebuilt the next time the extension config changes.
 */
final class SystemTable
{
	public const TABLE = 'system';

	/**
	 * What the table was last reconciled against: the connection and the extension config.
	 */
	private static ?string $stamp = null;

	/**
	 * Describes the table.
	 *
	 * @return array<string, mixed>
	 *   The schema definition.
	 */
	public static function schema(): array
	{
		return [
			'description' => 'Drupal 7 view of the installed extensions, kept by anachron.',
			'fields' => [
				'filename' => [
					'type' => 'varchar',
					'length' => 255,
					'not null' => true,
					'default' => '',
				],
				'name' => [
					'type' => 'varchar',
					'length' => 255,
					'not null' => true,
					'default' => '',
				],
				'type' => [
					'type' => 'varchar',
					'length' => 12,
					'not null' => true,
					'default' => '',
				],
				'owner' => [
					'type' => 'varchar',
					'length' => 255,
					'not null' => true,
					'default' => '',
				],
				'status' => ['type' => 'int', 'not null' => true, 'default' => 0],
				'bootstrap' => ['type' => 'int', 'not null' => true, 'default' => 0],
				'schema_version' => ['type' => 'int', 'not null' => true, 'default' => -1],
				'weight' => ['type' => 'int', 'not null' => true, 'default' => 0],
				'info' => ['type' => 'blob', 'size' => 'normal'],
			],
			'primary key' => ['name', 'type'],
		];
	}

	/**
	 * Creates the table when missing and brings its rows in line with the extension lists.
	 */
	public static function sync(Connection $db): void
	{
		$stamp = spl_object_id($db) . md5(serialize(\Drupal::config('core.extension')->get()));
		if ($stamp === self::$stamp) {
			return;
		}
		if (!$db->schema()->tableExists(self::TABLE)) {
			$db->schema()->createTable(self::TABLE, self::schema());
		}
		$existing = [];
		foreach ($db->select(self::TABLE, 's')->fields('s')->execute() as $row) {
			$existing[$row->type . ':' . $row->name] = $row;
		}
		$wanted = self::wanted();
		$transaction = $db->startTransaction();
		foreach ($wanted as $key => $row) {
			$have = $existing[$key] ?? null;
			unset($existing[$key]);
			if ($have === null) {
				$db->insert(self::TABLE)->fields($row)->execute();
			} elseif (
				$have->filename !== $row['filename'] ||
				(int) $have->status !== $row['status'] ||
				(int) $have->weight !== $row['weight'] ||
				(int) $have->schema_version !== $row['schema_version']
			) {
				$db->update(self::TABLE)
					->fields($row)
					->condition('name', $row['name'])
					->condition('type', $row['type'])
					->execute();
			}
		}
		foreach ($existing as $row) {
			$db->delete(self::TABLE)
				->condition('name', $row->name)
				->condition('type', $row->type)
				->execute();
		}
		unset($transaction);
		self::$stamp = $stamp;
	}

	/**
	 * Applies module weights that legacy code wrote to the table to the extension config.
	 *
	 * Weights take effect in the container built after this request, as in Drupal 7 where a
	 * weight change waited for the hook implementation cache to be rebuilt.
	 *
	 * @return array<string, int>
	 *   The modules whose weight changed.
	 */
	public static function flush(Connection $db): array
	{
		if (!$db->schema()->tableExists(self::TABLE)) {
			return [];
		}
		$config = \Drupal::configFactory()->getEditable('core.extension');
		$modules = $config->get('module') ?? [];
		$changed = [];
		$rows = $db
			->select(self::TABLE, 's')
			->fields('s', ['name', 'weight'])
			->condition('type', 'module')
			->condition('status', 1)
			->execute();
		foreach ($rows as $row) {
			if (isset($modules[$row->name]) && (int) $modules[$row->name] !== (int) $row->weight) {
				$modules[$row->name] = (int) $row->weight;
				$changed[$row->name] = (int) $row->weight;
			}
		}
		if ($changed === []) {
			return [];
		}
		$config->set('module', module_config_sort($modules))->save();
		\Drupal::service('kernel')->invalidateContainer();
		foreach ($changed as $name => $weight) {
			CompatibilityRecord::note(
				'system table',
				CompatibilityRecord::CHANGED,
				"$name weight $weight",
			);
			\Drupal::logger('anachron')->notice(
				'The weight of @module was set to @weight through the legacy system table.',
				['@module' => $name, '@weight' => $weight],
			);
		}
		return $changed;
	}

	/**
	 * Builds the rows the extension lists call for.
	 *
	 * @return array<string, array<string, mixed>>
	 *   The rows keyed by type and name.
	 */
	private static function wanted(): array
	{
		$installed = \Drupal::config('core.extension');
		$rows = [];
		foreach (
			['module' => 'extension.list.module', 'theme' => 'extension.list.theme']
			as $type => $service
		) {
			$list = \Drupal::service($service);
			$on = $installed->get($type) ?? [];
			$infos = $list->getAllAvailableInfo();
			foreach ($list->getList() as $name => $extension) {
				$status = isset($on[$name]) ? 1 : 0;
				$rows["$type:$name"] = [
					'filename' => $extension->getPathname(),
					'name' => (string) $name,
					'type' => $type,
					'owner' => '',
					'status' => $status,
					'bootstrap' => 0,
					'schema_version' =>
						$status === 1 && $type === 'module'
							? (int) \Drupal::service(
								'update.update_hook_registry',
							)->getInstalledVersion($name)
							: -1,
					'weight' => $status === 1 && $type === 'module' ? (int) $on[$name] : 0,
					'info' => serialize($infos[$name] ?? []),
				];
			}
		}
		return $rows;
	}
}

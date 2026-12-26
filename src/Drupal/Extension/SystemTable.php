<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Database\Connection;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * A Drupal 7 `{system}` table for legacy code, kept in step with Drupal 11's extension state.
 *
 * Legacy modules write to the table from `hook_install()` and read the extension list from it.
 * A status write installs or uninstalls the module at once, as Drupal 7's module_enable() and
 * module_disable() did. A schema version goes to the `system.schema` key value store, a weight
 * goes to the extension config, and inserted or deleted rows are kept in state so later reads
 * return them.
 */
final class SystemTable
{
	public const TABLE = 'system';

	private const STATE = 'anachron.system_table';

	private const SCHEMA = 'system.schema';

	/**
	 * What the table was last reconciled against: the connection and the extension config.
	 */
	private static ?string $stamp = null;

	/**
	 * Set while a status change runs, so the writes the installer makes do not start another.
	 */
	private static bool $applying = false;

	/**
	 * Set while the rows are being written, so a query made from a hook does not start again.
	 */
	private static bool $syncing = false;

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
		// with no container the rows written last are all there is to read
		if (self::$syncing || !\Drupal::hasContainer()) {
			return;
		}
		$stamp = spl_object_id($db) . md5(serialize(\Drupal::config('core.extension')->get()));
		if ($stamp === self::$stamp) {
			return;
		}
		// reading the extension lists runs hooks, and a drupal 7 one may query this table
		self::$syncing = true;
		try {
			self::fill($db);
		} finally {
			self::$syncing = false;
		}
		self::$stamp = $stamp;
	}

	/**
	 * Creates the table when missing and writes the current rows.
	 */
	private static function fill(Connection $db): void
	{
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
	}

	/**
	 * Applies what legacy code wrote to the table, after a write.
	 *
	 * A status change installs or uninstalls the module. A schema version goes to the key value
	 * store. Inserted and deleted rows go to state. Module weights are applied to the extension
	 * config, which orders hooks in Drupal 11; they take effect in the container built after this
	 * request, as in Drupal 7 where a weight change waited for the hook implementation cache to be
	 * rebuilt.
	 *
	 * @return array<string, int>
	 *   The modules whose weight changed.
	 */
	public static function flush(Connection $db): array
	{
		if (self::$applying || !$db->schema()->tableExists(self::TABLE)) {
			return [];
		}
		$table = [];
		foreach ($db->select(self::TABLE, 's')->fields('s')->execute() as $row) {
			$table[$row->type . ':' . $row->name] = (array) $row;
		}
		$diff = self::diff($table, self::coreRows(), self::state());
		\Drupal::state()->set(self::STATE, $diff['state']);
		self::runGuarded(static function () use ($diff): void {
			foreach ($diff['status'] as $name => $enable) {
				self::setStatus($name, $enable);
			}
		});
		foreach ($diff['schema'] as $name => $version) {
			\Drupal::keyValue(self::SCHEMA)->set($name, $version);
		}
		return self::flushWeights($db);
	}

	/**
	 * Runs a callback unless a status change is already running.
	 *
	 * @return mixed
	 *   The callback's answer, or null when the call was skipped because one is running.
	 */
	public static function runGuarded(callable $run): mixed
	{
		if (self::$applying) {
			return null;
		}
		self::$applying = true;
		try {
			return $run();
		} finally {
			self::$applying = false;
		}
	}

	/**
	 * Works out what a write to the table changed, against the rows the extension lists call for.
	 *
	 * @param array<string, array<string, mixed>> $table
	 *   The rows as the table holds them, keyed by type and name.
	 * @param array<string, array<string, mixed>> $core
	 *   The rows the extension lists call for, before state is applied.
	 * @param array{inserted: array<string, array<string, mixed>>, deleted: array<string, true>} $state
	 *   The inserted and deleted rows recorded so far.
	 *
	 * @return array<string, mixed>
	 *   The keys `state` (inserted and deleted rows), `status` (module names to enable or
	 *   disable) and `schema` (module names to schema versions).
	 */
	public static function diff(array $table, array $core, array $state): array
	{
		$inserted = $state['inserted'];
		$deleted = $state['deleted'];
		$wanted = $inserted + array_diff_key($core, $deleted);
		foreach ($table as $key => $row) {
			if (!isset($wanted[$key])) {
				$inserted[$key] = $row;
				unset($deleted[$key]);
			}
		}
		foreach ($wanted as $key => $row) {
			if (!isset($table[$key])) {
				unset($inserted[$key]);
				if (isset($core[$key])) {
					$deleted[$key] = true;
				}
			}
		}
		$status = [];
		$schema = [];
		foreach ($table as $key => $row) {
			if (!isset($wanted[$key])) {
				continue;
			}
			if (isset($inserted[$key])) {
				$inserted[$key] = $row;
				continue;
			}
			if ($row['type'] !== 'module') {
				continue;
			}
			if ((int) $row['status'] !== (int) $core[$key]['status']) {
				$status[$row['name']] = (int) $row['status'] === 1;
			}
			if ((int) $row['schema_version'] !== (int) $core[$key]['schema_version']) {
				$schema[$row['name']] = (int) $row['schema_version'];
			}
		}
		return [
			'state' => ['inserted' => $inserted, 'deleted' => $deleted],
			'status' => $status,
			'schema' => $schema,
		];
	}

	/**
	 * Installs or uninstalls a module through the module installer, and records a refusal if it fails.
	 */
	private static function setStatus(string $name, bool $enable): void
	{
		$done = false;
		$reason = 'the module installer declined the change';
		try {
			$installer = \Drupal::service('module_installer');
			$done = $enable ? $installer->install([$name]) : $installer->uninstall([$name]);
		} catch (\Throwable $error) {
			$reason = $error->getMessage();
		}
		if ($done) {
			CompatibilityRecord::note(
				'system table',
				CompatibilityRecord::CHANGED,
				$name . ' status set to ' . ($enable ? '1' : '0'),
			);
			return;
		}
		CompatibilityRecord::note(
			'system table',
			CompatibilityRecord::REFUSED,
			"$name status could not be set: $reason",
		);
	}

	/**
	 * Applies module weights that legacy code wrote to the table to the extension config.
	 *
	 * @return array<string, int>
	 *   The modules whose weight changed.
	 */
	private static function flushWeights(Connection $db): array
	{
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
	 * The inserted and deleted rows recorded in state.
	 *
	 * @return array{inserted: array<string, array<string, mixed>>, deleted: array<string, true>}
	 *   The state, with both keys present.
	 */
	private static function state(): array
	{
		$state = \Drupal::state()->get(self::STATE, []);
		return ['inserted' => $state['inserted'] ?? [], 'deleted' => $state['deleted'] ?? []];
	}

	/**
	 * The rows the table should hold: the extension lists, then the inserted rows, minus the deleted ones.
	 *
	 * @return array<string, array<string, mixed>>
	 *   The rows keyed by type and name.
	 */
	private static function wanted(): array
	{
		$state = self::state();
		return $state['inserted'] + array_diff_key(self::coreRows(), $state['deleted']);
	}

	/**
	 * Builds the rows the extension lists call for.
	 *
	 * @return array<string, array<string, mixed>>
	 *   The rows keyed by type and name.
	 */
	private static function coreRows(): array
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
							? self::schemaVersion((string) $name)
							: -1,
					'weight' => $status === 1 && $type === 'module' ? (int) $on[$name] : 0,
					'info' => serialize($infos[$name] ?? []),
				];
			}
		}
		return $rows;
	}

	/**
	 * The schema version a legacy write stored, or the one the update registry holds.
	 */
	private static function schemaVersion(string $name): int
	{
		$stored = \Drupal::keyValue(self::SCHEMA)->get($name);
		return $stored !== null
			? (int) $stored
			: (int) \Drupal::service('update.update_hook_registry')->getInstalledVersion($name);
	}
}

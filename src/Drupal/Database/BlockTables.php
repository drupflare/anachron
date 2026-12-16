<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;

/**
 * The Drupal 7 block, block_role, block_custom and block_node_type tables.
 *
 * Drupal 11 places blocks as block config entities and custom blocks as block_content entities, so
 * none of the four tables exists. The tables are created on first use and rewritten when the
 * entities change, so a write by legacy code is lost at the next sync. A block whose role or
 * content type condition is negated is left out: Drupal 7 cannot express the negation, and showing
 * the block would widen access.
 */
final class BlockTables
{
	public const BLOCK = 'block';

	public const BLOCK_ROLE = 'block_role';

	public const BLOCK_CUSTOM = 'block_custom';

	public const BLOCK_NODE_TYPE = 'block_node_type';

	private const NAMES = 'block|block_role|block_custom|block_node_type';

	private const STATE_KEY = 'anachron.d7_block_ids';

	private const CUSTOM_PREFIX = 'block_content:';

	/**
	 * The connection the tables were last created on.
	 */
	private static ?int $ready = null;

	/**
	 * What the tables were last written from: the connection and the config and custom block state.
	 */
	private static ?string $stamp = null;

	/**
	 * Drops what was remembered about the connection and the config.
	 */
	public static function forget(): void
	{
		self::$ready = null;
		self::$stamp = null;
	}

	/**
	 * Tells whether a table name is one of the four.
	 */
	public static function handles(string $table): bool
	{
		return in_array(
			$table,
			[self::BLOCK, self::BLOCK_ROLE, self::BLOCK_CUSTOM, self::BLOCK_NODE_TYPE],
			true,
		);
	}

	/**
	 * Tells whether a query names one of the four in braces.
	 */
	public static function mentions(string $query): bool
	{
		return preg_match('/\{(?:' . self::NAMES . ')\}/', $query) === 1;
	}

	/**
	 * Describes the four tables, keyed by name.
	 *
	 * @return array<string, array<string, mixed>>
	 *   The schema definitions.
	 */
	public static function schemas(): array
	{
		return [
			self::BLOCK => [
				'description' => 'Drupal 7 view of the block placements, kept by anachron.',
				'fields' => [
					'bid' => ['type' => 'int', 'not null' => true],
					'module' => [
						'type' => 'varchar',
						'length' => 64,
						'not null' => true,
						'default' => '',
					],
					'delta' => [
						'type' => 'varchar',
						'length' => 255,
						'not null' => true,
						'default' => '0',
					],
					'theme' => [
						'type' => 'varchar',
						'length' => 64,
						'not null' => true,
						'default' => '',
					],
					'status' => [
						'type' => 'int',
						'size' => 'tiny',
						'not null' => true,
						'default' => 0,
					],
					'weight' => ['type' => 'int', 'not null' => true, 'default' => 0],
					'region' => [
						'type' => 'varchar',
						'length' => 64,
						'not null' => true,
						'default' => '',
					],
					'custom' => [
						'type' => 'int',
						'size' => 'tiny',
						'not null' => true,
						'default' => 0,
					],
					'visibility' => [
						'type' => 'int',
						'size' => 'tiny',
						'not null' => true,
						'default' => 0,
					],
					'pages' => ['type' => 'text', 'not null' => true],
					'title' => [
						'type' => 'varchar',
						'length' => 255,
						'not null' => true,
						'default' => '',
					],
					'cache' => [
						'type' => 'int',
						'size' => 'tiny',
						'not null' => true,
						'default' => -1,
					],
				],
				'primary key' => ['bid'],
				'unique keys' => ['tmd' => ['theme', 'module', 'delta']],
				'indexes' => ['list' => ['theme', 'status', 'region', 'weight', 'module']],
			],
			self::BLOCK_ROLE => [
				'description' => 'Drupal 7 view of the role limits on blocks, kept by anachron.',
				'fields' => [
					'module' => ['type' => 'varchar', 'length' => 64, 'not null' => true],
					'delta' => ['type' => 'varchar', 'length' => 255, 'not null' => true],
					'rid' => ['type' => 'varchar', 'length' => 64, 'not null' => true],
				],
				'primary key' => ['module', 'delta', 'rid'],
				'indexes' => ['rid' => ['rid']],
			],
			self::BLOCK_CUSTOM => [
				'description' => 'Drupal 7 view of the custom blocks, kept by anachron.',
				'fields' => [
					'bid' => ['type' => 'int', 'unsigned' => true, 'not null' => true],
					'body' => ['type' => 'text', 'size' => 'big'],
					'info' => [
						'type' => 'varchar',
						'length' => 255,
						'not null' => true,
						'default' => '',
					],
					'format' => ['type' => 'varchar', 'length' => 255],
				],
				'primary key' => ['bid'],
				'unique keys' => ['info' => ['info']],
			],
			self::BLOCK_NODE_TYPE => [
				'description' =>
					'Drupal 7 view of the content type limits on blocks, kept by anachron.',
				'fields' => [
					'module' => ['type' => 'varchar', 'length' => 64, 'not null' => true],
					'delta' => ['type' => 'varchar', 'length' => 255, 'not null' => true],
					'type' => ['type' => 'varchar', 'length' => 32, 'not null' => true],
				],
				'primary key' => ['module', 'delta', 'type'],
				'indexes' => ['type' => ['type']],
			],
		];
	}

	/**
	 * Creates the tables when missing and brings their rows in line with the block entities.
	 */
	public static function sync(Connection $db): void
	{
		if (self::$ready !== spl_object_id($db)) {
			foreach (self::schemas() as $table => $definition) {
				if (!$db->schema()->tableExists($table)) {
					$db->schema()->createTable($table, $definition);
				}
			}
			self::$ready = spl_object_id($db);
			self::$stamp = null;
		}
		$stamp = spl_object_id($db) . md5(serialize(self::state($db)));
		if ($stamp === self::$stamp) {
			return;
		}
		$rows = self::rows();
		self::mirror($db, self::BLOCK, ['bid'], $rows[self::BLOCK]);
		self::mirror($db, self::BLOCK_ROLE, ['module', 'delta', 'rid'], $rows[self::BLOCK_ROLE]);
		self::mirror($db, self::BLOCK_CUSTOM, ['bid'], $rows[self::BLOCK_CUSTOM]);
		self::mirror(
			$db,
			self::BLOCK_NODE_TYPE,
			['module', 'delta', 'type'],
			$rows[self::BLOCK_NODE_TYPE],
		);
		self::$stamp = $stamp;
	}

	/**
	 * Reads what the rows come from, so a change to any of it changes the stamp.
	 *
	 * @return array<string, mixed>
	 *   The raw block config and the custom block tables.
	 */
	private static function state(Connection $db): array
	{
		$factory = Drupal::configFactory();
		$state = [];
		foreach ($factory->loadMultiple($factory->listAll('block.block.')) as $name => $config) {
			$state[$name] = $config->getRawData();
		}
		foreach (['block_content_field_data', 'block_content__body'] as $table) {
			if ($db->schema()->tableExists($table)) {
				$state[$table] = $db->select($table)->fields($table)->execute()->fetchAll();
			}
		}
		return $state;
	}

	/**
	 * Builds the rows of the four tables from the block and block_content entities.
	 *
	 * @return array<string, list<array<string, mixed>>>
	 *   The rows of each table, keyed by table name.
	 */
	private static function rows(): array
	{
		$rows = [
			self::BLOCK => [],
			self::BLOCK_ROLE => [],
			self::BLOCK_CUSTOM => [],
			self::BLOCK_NODE_TYPE => [],
		];
		$customs = [];
		if (Drupal::moduleHandler()->moduleExists('block_content')) {
			$customs = Drupal::entityTypeManager()->getStorage('block_content')->loadMultiple();
		}
		$rows[self::BLOCK_CUSTOM] = self::customRows($customs);
		if (!Drupal::moduleHandler()->moduleExists('block')) {
			return $rows;
		}

		$uuids = [];
		foreach ($customs as $custom) {
			$uuids[$custom->uuid()] = (string) $custom->id();
		}
		$definitions = Drupal::service('plugin.manager.block');
		$seen = [];
		foreach (Drupal::entityTypeManager()->getStorage('block')->loadMultiple() as $block) {
			$plugin = $block->getPluginId();
			$definition = $definitions->getDefinition($plugin, false);
			if ($definition === null) {
				continue;
			}
			$placement = self::placement($plugin, (string) $definition['provider'], $uuids);
			if ($placement === null) {
				continue;
			}
			[$module, $delta] = $placement;
			$theme = (string) $block->getTheme();
			$conditions = $block->getVisibility();
			$negated =
				!empty($conditions['user_role']['negate']) ||
				!empty($conditions['entity_bundle:node']['negate']);
			$key = "$theme\0$module\0$delta";
			if ($negated || isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;

			$pages = (string) ($conditions['request_path']['pages'] ?? '');
			$listed = $pages !== '' && empty($conditions['request_path']['negate']);
			$settings = $block->getPlugin()->getConfiguration();
			$rows[self::BLOCK][] = [
				'bid' => self::idFor("block:{$block->id()}"),
				'module' => $module,
				'delta' => $delta,
				'theme' => $theme,
				'status' => $block->status() ? 1 : 0,
				'weight' => (int) $block->getWeight(),
				'region' => (string) $block->getRegion(),
				'custom' => 0,
				'visibility' => $listed ? 1 : 0,
				'pages' => $pages,
				'title' => empty($settings['label_display']) ? '' : (string) $block->label(),
				'cache' => -1,
			];
			foreach (array_keys($conditions['user_role']['roles'] ?? []) as $rid) {
				$rows[self::BLOCK_ROLE][] = ['module' => $module, 'delta' => $delta, 'rid' => $rid];
			}
			foreach (array_keys($conditions['entity_bundle:node']['bundles'] ?? []) as $type) {
				$rows[self::BLOCK_NODE_TYPE][] = [
					'module' => $module,
					'delta' => $delta,
					'type' => $type,
				];
			}
		}
		return $rows;
	}

	/**
	 * Builds one block_custom row per custom block.
	 *
	 * A second custom block with the same info is left out, as the Drupal 7 unique key requires.
	 *
	 * @param array<int|string, ContentEntityInterface> $customs
	 *   The custom block entities.
	 *
	 * @return list<array<string, mixed>>
	 *   The rows.
	 */
	private static function customRows(array $customs): array
	{
		$rows = [];
		$infos = [];
		foreach ($customs as $custom) {
			$info = (string) $custom->label();
			if (isset($infos[$info])) {
				continue;
			}
			$infos[$info] = true;
			$body = $custom->hasField('body') ? $custom->get('body') : null;
			$hasBody = $body && !$body->isEmpty();
			$rows[] = [
				'bid' => (int) $custom->id(),
				'body' => $hasBody ? (string) $body->value : '',
				'info' => $info,
				'format' => $hasBody ? $body->format : null,
			];
		}
		return $rows;
	}

	/**
	 * Gives a placed block its Drupal 7 module and delta.
	 *
	 * A custom block is the block module with the custom block's ID as delta. Any other block takes
	 * its provider as module, and its delta is the plugin ID without the provider prefix and the
	 * trailing "_block".
	 *
	 * @param string $plugin
	 *   The plugin ID of the placed block.
	 * @param string $provider
	 *   The module that provides the plugin.
	 * @param array<string, string> $uuids
	 *   The custom block IDs keyed by UUID.
	 *
	 * @return array{0: string, 1: string}|null
	 *   The module and delta, or null when the custom block no longer exists.
	 */
	private static function placement(string $plugin, string $provider, array $uuids): ?array
	{
		if (str_starts_with($plugin, self::CUSTOM_PREFIX)) {
			$uuid = substr($plugin, strlen(self::CUSTOM_PREFIX));
			return isset($uuids[$uuid]) ? ['block', $uuids[$uuid]] : null;
		}
		$delta = str_starts_with($plugin, $provider . '_')
			? substr($plugin, strlen($provider) + 1)
			: $plugin;
		if (str_ends_with($delta, '_block')) {
			$delta = substr($delta, 0, -strlen('_block'));
		}
		return [$provider, $delta];
	}

	/**
	 * Writes the difference between a table and the rows it should hold.
	 *
	 * @param Connection $db
	 *   The connection.
	 * @param string $table
	 *   The table to bring in line.
	 * @param string[] $primary
	 *   The key columns.
	 * @param list<array<string, mixed>> $wanted
	 *   The rows the table should hold.
	 */
	private static function mirror(
		Connection $db,
		string $table,
		array $primary,
		array $wanted,
	): void {
		$existing = [];
		foreach ($db->select($table, 't')->fields('t')->execute() as $row) {
			$row = (array) $row;
			$existing[self::key($primary, $row)] = $row;
		}
		$transaction = $db->startTransaction();
		foreach ($wanted as $row) {
			$key = self::key($primary, $row);
			$have = $existing[$key] ?? null;
			unset($existing[$key]);
			if ($have === null) {
				$db->insert($table)->fields($row)->execute();
			} elseif (!self::same($have, $row)) {
				$update = $db->update($table)->fields($row);
				foreach ($primary as $column) {
					$update->condition($column, $row[$column]);
				}
				$update->execute();
			}
		}
		foreach ($existing as $row) {
			$delete = $db->delete($table);
			foreach ($primary as $column) {
				$delete->condition($column, $row[$column]);
			}
			$delete->execute();
		}
		unset($transaction);
	}

	/**
	 * Joins a row's key columns into one string.
	 *
	 * @param string[] $primary
	 *   The key columns.
	 * @param array<string, mixed> $row
	 *   The row.
	 */
	private static function key(array $primary, array $row): string
	{
		return implode("\0", array_map(static fn($column) => (string) $row[$column], $primary));
	}

	/**
	 * Tells whether a stored row holds the same values as a wanted one.
	 *
	 * @param array<string, mixed> $have
	 *   The stored row.
	 * @param array<string, mixed> $row
	 *   The wanted row.
	 */
	private static function same(array $have, array $row): bool
	{
		foreach ($row as $column => $value) {
			if ((string) ($have[$column] ?? '') !== (string) $value) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The stable integer for a block placement, kept in state so it never changes once assigned.
	 */
	private static function idFor(string $key): int
	{
		$state = Drupal::state();
		$ids = $state->get(self::STATE_KEY, []);
		if (!isset($ids[$key])) {
			$ids[$key] = $ids === [] ? 1 : max($ids) + 1;
			$state->set(self::STATE_KEY, $ids);
		}
		return $ids[$key];
	}
}

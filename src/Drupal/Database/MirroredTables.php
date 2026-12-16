<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal;
use Drupal\Core\Database\Connection;
use Drupal\field\Entity\FieldConfig;
use Drupflare\Anachron\Drupal\Field\LegacyFieldIds;
use Drupflare\Anachron\Drupal\Field\LegacyFieldInstance;

/**
 * The Drupal 7 field_config, field_config_instance, registry and registry_file tables.
 *
 * Drupal 11 keeps fields in config entities and has no class registry, so none of the four tables
 * exists, and a legacy query that names one fails with "no such table". The tables are created on
 * first use. The two field tables mirror the field storages and field configs and are rewritten
 * when that config changes, so a write by legacy code is lost at the next sync. The registry
 * tables start empty and are ordinary tables, because Drupal 11 loads classes through
 * Composer and nothing fills them.
 */
final class MirroredTables
{
	public const FIELD_CONFIG = 'field_config';

	public const FIELD_INSTANCE = 'field_config_instance';

	public const REGISTRY = 'registry';

	public const REGISTRY_FILE = 'registry_file';

	private const NAMES = 'field_config|field_config_instance|registry|registry_file';

	private const INSTANCE_COLUMNS = [
		'id',
		'field_id',
		'field_name',
		'entity_type',
		'bundle',
		'deleted',
	];

	/**
	 * The connection the tables were last created on.
	 */
	private static ?int $ready = null;

	/**
	 * What the field tables were last written from: the connection and the field config.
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
			[self::FIELD_CONFIG, self::FIELD_INSTANCE, self::REGISTRY, self::REGISTRY_FILE],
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
		$name = ['type' => 'varchar', 'length' => 32, 'not null' => true];
		$flag = ['type' => 'int', 'size' => 'tiny', 'not null' => true, 'default' => 0];
		$text = ['type' => 'varchar', 'length' => 128, 'not null' => true, 'default' => ''];
		return [
			self::FIELD_CONFIG => [
				'description' => 'Drupal 7 view of the field storages, kept by anachron.',
				'fields' => [
					'id' => ['type' => 'int', 'not null' => true],
					'field_name' => $name,
					'type' => $text,
					'module' => $text,
					'active' => $flag,
					'storage_type' => $text,
					'storage_module' => $text,
					'storage_active' => $flag,
					'locked' => $flag,
					'data' => ['type' => 'blob', 'size' => 'big', 'not null' => true],
					'cardinality' => $flag,
					'translatable' => $flag,
					'deleted' => $flag,
				],
				'primary key' => ['id'],
				'indexes' => ['field_name' => ['field_name'], 'type' => ['type']],
			],
			self::FIELD_INSTANCE => [
				'description' => 'Drupal 7 view of the field instances, kept by anachron.',
				'fields' => [
					'id' => ['type' => 'int', 'not null' => true],
					'field_id' => ['type' => 'int', 'not null' => true],
					'field_name' => $name,
					'entity_type' => $name,
					'bundle' => $text,
					'data' => ['type' => 'blob', 'size' => 'big', 'not null' => true],
					'deleted' => $flag,
				],
				'primary key' => ['id'],
				'indexes' => ['field_id' => ['field_id'], 'entity_type' => ['entity_type']],
			],
			self::REGISTRY => [
				'description' => 'Drupal 7 class registry. Empty, since Drupal 11 uses Composer.',
				'fields' => [
					'name' => [
						'type' => 'varchar',
						'length' => 255,
						'not null' => true,
						'default' => '',
					],
					'type' => [
						'type' => 'varchar',
						'length' => 9,
						'not null' => true,
						'default' => '',
					],
					'filename' => ['type' => 'varchar', 'length' => 255, 'not null' => true],
					'module' => [
						'type' => 'varchar',
						'length' => 255,
						'not null' => true,
						'default' => '',
					],
					'weight' => ['type' => 'int', 'not null' => true, 'default' => 0],
				],
				'primary key' => ['name', 'type'],
				'indexes' => ['hook' => ['type', 'weight', 'module']],
			],
			self::REGISTRY_FILE => [
				'description' =>
					'Drupal 7 registry file list. Empty, since Drupal 11 uses Composer.',
				'fields' => [
					'filename' => ['type' => 'varchar', 'length' => 255, 'not null' => true],
					'hash' => ['type' => 'varchar', 'length' => 64, 'not null' => true],
				],
				'primary key' => ['filename'],
			],
		];
	}

	/**
	 * Creates the tables when missing and brings the field tables in line with the field config.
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
		$stamp = spl_object_id($db) . md5(serialize(self::configState()));
		if ($stamp === self::$stamp) {
			return;
		}
		$fields = Drupal::moduleHandler()->moduleExists('field');
		self::mirror($db, self::FIELD_CONFIG, $fields ? self::fieldRows() : []);
		self::mirror($db, self::FIELD_INSTANCE, $fields ? self::instanceRows() : []);
		self::$stamp = $stamp;
	}

	/**
	 * Reads the config the field rows come from, so a change to it changes the stamp.
	 *
	 * @return array<string, array<string, mixed>>
	 *   The raw data of each config, keyed by name.
	 */
	private static function configState(): array
	{
		$factory = Drupal::configFactory();
		$names = array_merge(
			$factory->listAll('field.'),
			$factory->listAll('core.entity_form_display.'),
			$factory->listAll('core.entity_view_display.'),
		);
		$state = [];
		foreach ($factory->loadMultiple($names) as $name => $config) {
			$state[$name] = $config->getRawData();
		}
		return $state;
	}

	/**
	 * Builds one row per field name, as Drupal 7 had one field_config row per field.
	 *
	 * @return array<int, array<string, mixed>>
	 *   The rows keyed by id.
	 */
	private static function fieldRows(): array
	{
		$rows = [];
		foreach (field_info_fields() as $name => $field) {
			$id = LegacyFieldIds::storageId($name);
			$rows[$id] = [
				'id' => $id,
				'field_name' => $name,
				'type' => $field['type'],
				'module' => (string) $field['module'],
				'active' => 1,
				'storage_type' => 'field_sql_storage',
				'storage_module' => 'field_sql_storage',
				'storage_active' => 1,
				'locked' => (int) $field['locked'],
				'data' => serialize([
					'settings' => $field['settings'],
					'indexes' => $field['indexes'],
					'storage' => [
						'type' => 'field_sql_storage',
						'module' => 'field_sql_storage',
						'active' => 1,
						'settings' => [],
					],
				]),
				'cardinality' => (int) $field['cardinality'],
				'translatable' => (int) $field['translatable'],
				'deleted' => 0,
			];
		}
		return $rows;
	}

	/**
	 * Builds one row per field config.
	 *
	 * @return array<int, array<string, mixed>>
	 *   The rows keyed by id.
	 */
	private static function instanceRows(): array
	{
		$rows = [];
		foreach (FieldConfig::loadMultiple() as $config) {
			$instance = (new LegacyFieldInstance($config))->toArray();
			$id = LegacyFieldIds::instanceId((string) $config->id());
			$rows[$id] = [
				'id' => $id,
				'field_id' => LegacyFieldIds::storageId($config->getName()),
				'field_name' => $config->getName(),
				'entity_type' => $config->getTargetEntityTypeId(),
				'bundle' => $config->getTargetBundle(),
				'data' => serialize(array_diff_key($instance, array_flip(self::INSTANCE_COLUMNS))),
				'deleted' => 0,
			];
		}
		return $rows;
	}

	/**
	 * Writes the difference between a table and the rows it should hold.
	 *
	 * @param Connection $db
	 *   The connection.
	 * @param string $table
	 *   The table to bring in line.
	 * @param array<int, array<string, mixed>> $wanted
	 *   The rows keyed by id.
	 */
	private static function mirror(Connection $db, string $table, array $wanted): void
	{
		$existing = [];
		foreach ($db->select($table, 't')->fields('t')->execute() as $row) {
			$existing[(int) $row->id] = (array) $row;
		}
		$transaction = $db->startTransaction();
		foreach ($wanted as $id => $row) {
			$have = $existing[$id] ?? null;
			unset($existing[$id]);
			if ($have === null) {
				$db->insert($table)->fields($row)->execute();
			} elseif (!self::same($have, $row)) {
				$db->update($table)->fields($row)->condition('id', $id)->execute();
			}
		}
		if ($existing !== []) {
			$db->delete($table)->condition('id', array_keys($existing), 'IN')->execute();
		}
		unset($transaction);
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
}

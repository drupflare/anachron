<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal\Core\Database\Connection;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * The Drupal 7 `{variable}` table, answered from the state that variable_get() reads.
 *
 * Drupal 7 contrib code reads and deletes variables by name through the table. Drupal 11 keeps
 * variables in state, so the table is created on first use and mirrors every state key. The three
 * site names that variable_get() answers from `system.site` are mirrored from that config. A row
 * a legacy write changes is applied to state by flush(); a write to a config-backed name is
 * refused, because variable_get() would not read it back.
 */
final class VariableTable
{
	public const TABLE = 'variable';

	/**
	 * The variables variable_get() answers from config, with the config name and key for each.
	 */
	private const CONFIG = [
		'site_name' => ['system.site', 'name'],
		'site_slogan' => ['system.site', 'slogan'],
		'site_frontpage' => ['system.site', 'page.front'],
	];

	/**
	 * What the table was last reconciled against: the connection and the wanted rows.
	 */
	private static ?string $stamp = null;

	/**
	 * Tells whether a table name is the variable table.
	 */
	public static function handles(string $table): bool
	{
		return $table === self::TABLE;
	}

	/**
	 * Tells whether a query names the variable table in braces.
	 */
	public static function mentions(string $query): bool
	{
		return preg_match('/\{variable\}/', $query) === 1;
	}

	/**
	 * Describes the table.
	 *
	 * @return array<string, mixed>
	 *   The schema definition.
	 */
	public static function schema(): array
	{
		return [
			'description' => 'Drupal 7 variables, kept by anachron in Drupal 11 state.',
			'fields' => [
				'name' => [
					'type' => 'varchar',
					'length' => 128,
					'not null' => true,
					'default' => '',
				],
				'value' => ['type' => 'blob', 'size' => 'big', 'not null' => true],
			],
			'primary key' => ['name'],
		];
	}

	/**
	 * Creates the table when missing and brings its rows in line with the variables.
	 */
	public static function sync(Connection $db): void
	{
		$wanted = self::wanted();
		$stamp = spl_object_id($db) . md5(serialize($wanted));
		if ($stamp === self::$stamp) {
			return;
		}
		if (!$db->schema()->tableExists(self::TABLE)) {
			$db->schema()->createTable(self::TABLE, self::schema());
		}
		$existing = [];
		foreach (
			$db
				->select(self::TABLE, 'v')
				->fields('v', ['name', 'value'])
				->execute()
			as $row
		) {
			$existing[$row->name] = $row->value;
		}
		$transaction = $db->startTransaction();
		foreach ($wanted as $name => $value) {
			$stored = serialize($value);
			if (!array_key_exists($name, $existing)) {
				$db->insert(self::TABLE)
					->fields(['name' => $name, 'value' => $stored])
					->execute();
			} elseif ($existing[$name] !== $stored) {
				$db->update(self::TABLE)
					->fields(['value' => $stored])
					->condition('name', $name)
					->execute();
			}
		}
		foreach (array_keys(array_diff_key($existing, $wanted)) as $name) {
			$db->delete(self::TABLE)->condition('name', $name)->execute();
		}
		unset($transaction);
		self::$stamp = $stamp;
	}

	/**
	 * Applies the rows a legacy write left in the table to state, after the write.
	 */
	public static function flush(Connection $db): void
	{
		if (!$db->schema()->tableExists(self::TABLE)) {
			return;
		}
		$rows = [];
		foreach (
			$db
				->select(self::TABLE, 'v')
				->fields('v', ['name', 'value'])
				->execute()
			as $row
		) {
			$rows[$row->name] = $row->value;
		}
		$state = \Drupal::state();
		$stored = \Drupal::keyValue('state')->getAll();
		foreach ($rows as $name => $raw) {
			if (isset(self::CONFIG[$name])) {
				if ($raw !== serialize(self::configValue($name))) {
					CompatibilityRecord::note(
						'variable table',
						CompatibilityRecord::REFUSED,
						"$name is read from config; the legacy write was not applied",
					);
				}
				continue;
			}
			if (!array_key_exists($name, $stored) || $raw !== serialize($stored[$name])) {
				$state->set($name, unserialize($raw, ['allowed_classes' => false]));
			}
		}
		foreach (array_keys(array_diff_key($stored, $rows)) as $name) {
			if (!isset(self::CONFIG[$name])) {
				$state->delete($name);
			}
		}
	}

	/**
	 * The rows the table should hold: the state keys, then the config-backed names that are set.
	 *
	 * @return array<string, mixed>
	 *   The values keyed by variable name.
	 */
	private static function wanted(): array
	{
		$wanted = array_diff_key(\Drupal::keyValue('state')->getAll(), self::CONFIG);
		foreach (array_keys(self::CONFIG) as $name) {
			$value = self::configValue($name);
			if ($value !== null) {
				$wanted[$name] = $value;
			}
		}
		return $wanted;
	}

	/**
	 * Reads a config-backed variable the way variable_get() does.
	 */
	private static function configValue(string $name): mixed
	{
		[$config, $key] = self::CONFIG[$name];
		return \Drupal::config($config)->get($key);
	}
}

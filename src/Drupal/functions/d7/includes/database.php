<?php

/**
 * @file
 * Drupal 7 functions from includes/database.
 */

declare(strict_types=1);

use Drupal\Core\Database\Database;

if (!function_exists('db_ignore_slave')) {
	/**
	 * Reads from the primary for a while after a write, as Drupal 7's db_ignore_slave() did.
	 *
	 * The replica kill switch sets the session delay that later requests read. The replica
	 * target is also ignored for this request, which the kill switch alone does not do.
	 * On a site with one database the kill switch sets nothing and no replica is ignored.
	 */
	function db_ignore_slave()
	{
		\Drupal::service('database.replica_kill_switch')->trigger();
		if (isset(Database::getConnectionInfo()['replica'])) {
			Database::ignoreTarget('default', 'replica');
		}
	}
}

if (!function_exists('db_next_id')) {
	/**
	 * Returns the next value of the sequences table, as Drupal 7's db_next_id() did.
	 *
	 * Drupal 11 has no sequences table, so the first call creates it. A value already in use
	 * pushes the sequence past it, as Drupal 7 did after an import.
	 *
	 * @param int $existing_id
	 *   The highest id already in use, or 0.
	 *
	 * @return int
	 *   A number larger than any returned before for this sequence.
	 */
	function db_next_id(int $existing_id = 0): int
	{
		$connection = \Drupal::database();
		$schema = $connection->schema();
		if (!$schema->tableExists('sequences')) {
			$schema->createTable('sequences', [
				'description' => 'Stores IDs.',
				'fields' => [
					'value' => [
						'description' => 'The value of the sequence.',
						'type' => 'serial',
						'unsigned' => true,
						'not null' => true,
					],
				],
				'primary key' => ['value'],
			]);
		}

		$newId = (int) $connection
			->insert('sequences')
			->useDefaults(['value'])
			->execute();
		// every stored value is below $newId, so $existing_id + 1 cannot collide
		if ($existing_id >= $newId) {
			$newId = (int) $connection
				->insert('sequences')
				->fields(['value' => $existing_id + 1])
				->execute();
		}
		return $newId;
	}
}

if (!function_exists('db_set_active')) {
	/**
	 * Switches the active database connection, as Drupal 7's db_set_active() did.
	 *
	 * @param string $key
	 *   The connection key to activate.
	 *
	 * @return string|null
	 *   The previously active connection key.
	 */
	function db_set_active($key = 'default')
	{
		return Database::setActiveConnection($key);
	}
}

if (!function_exists('db_escape_table')) {
	/**
	 * Restricts a table name to safe characters, as Drupal 7's db_escape_table() did.
	 *
	 * @param string $table
	 *   The table name.
	 *
	 * @return string
	 *   The escaped table name.
	 */
	function db_escape_table($table)
	{
		return \Drupal::database()->escapeTable($table);
	}
}

if (!function_exists('db_escape_field')) {
	/**
	 * Restricts a column or constraint name to safe characters, as Drupal 7's db_escape_field() did.
	 *
	 * Drupal 11's escapeField() also quotes the name, which would break a name used as a key or a
	 * field in a builder, so only the character filter is kept.
	 *
	 * @param string $field
	 *   The field name.
	 *
	 * @return string
	 *   The field name with every character except letters, digits, underscores and dots removed.
	 */
	function db_escape_field($field)
	{
		return preg_replace('/[^A-Za-z0-9_.]+/', '', (string) $field);
	}
}

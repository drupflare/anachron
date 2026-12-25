<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal\Core\Database\Connection;

/**
 * Builds the `$spec` that Drupal 11's `Schema::addIndex()` requires and Drupal 7 did not take.
 *
 * Only MySQL reads it: its index normalisation throws for an indexed column the spec does not
 * describe. SQLite and PostgreSQL ignore it, so they get an empty spec.
 */
final class IndexSpec
{
	/**
	 * Describes the indexed columns of a live table.
	 *
	 * @param Connection $connection
	 *   The connection the table lives on.
	 * @param string $table
	 *   The table name, without the prefix.
	 * @param array<int, string|array{string, int}> $fields
	 *   The index fields, as Drupal 7 takes them: a column name or a name with a prefix length.
	 *
	 * @return array<string, mixed>
	 *   The `$spec` for `addIndex()`.
	 */
	public static function for(Connection $connection, string $table, array $fields): array
	{
		if ($connection->databaseType() !== 'mysql') {
			return [];
		}
		$names = array_map(
			static fn($field): string => is_array($field) ? $field[0] : $field,
			$fields,
		);
		$columns = [];
		foreach ($connection->query('SHOW COLUMNS FROM {' . $table . '}')->fetchAll() as $row) {
			if (in_array($row->Field, $names, true)) {
				$columns[$row->Field] = $row->Type;
			}
		}
		return ['fields' => self::fields($columns)];
	}

	/**
	 * Turns the column types that `SHOW COLUMNS` reports into field specifications.
	 *
	 * @param array<string, string> $columns
	 *   Column name to MySQL type, such as `varchar(255)` or `int(10) unsigned`.
	 *
	 * @return array<string, array{type: string, mysql_type: string, length?: int}>
	 *   The field specifications, keyed by column name.
	 */
	public static function fields(array $columns): array
	{
		$fields = [];
		foreach ($columns as $name => $type) {
			preg_match('/^([a-z]+)(?:\((\d+))?/', strtolower($type), $match);
			$field = ['type' => $match[1], 'mysql_type' => strtoupper($match[1])];
			if (isset($match[2])) {
				$field['length'] = (int) $match[2];
			}
			$fields[$name] = $field;
		}
		return $fields;
	}
}

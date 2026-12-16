<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;

/**
 * Presents Drupal 11 entity storage as one or more Drupal 7 tables, for reads.
 *
 * Drupal 11 splits an entity over a base table and a data table, moves fields out of the row and
 * keys vocabularies by machine name, so a Drupal 7 query on the old table fails or reads the wrong
 * columns. A view answers it with a subselect that has the Drupal 7 columns. The select must use
 * literal expressions only, never placeholders, so the same select serves a builder and a raw
 * query string.
 */
interface EntityTableViewInterface
{
	/**
	 * Names the Drupal 7 tables this view serves.
	 *
	 * @return array<string, string>
	 *   The entity type ID behind each table, keyed by table name.
	 */
	public static function tables(): array;

	/**
	 * Builds the subselect that has the Drupal 7 columns of a table.
	 *
	 * @param Connection $db
	 *   The connection.
	 * @param string $table
	 *   One of the names tables() lists.
	 *
	 * @return SelectInterface
	 *   A select with no placeholders.
	 */
	public static function select(Connection $db, string $table): SelectInterface;
}

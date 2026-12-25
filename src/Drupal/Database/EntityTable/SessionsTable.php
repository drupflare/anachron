<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database\EntityTable;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupflare\Anachron\Drupal\Database\EntityTableViewInterface;

/**
 * The Drupal 7 sessions table, as an empty table.
 *
 * Drupal 11 keeps no session rows in the database, so no other session's rows can be read. A join
 * on sessions finds nothing, which is what a single editor sees in Drupal 7: ctools object locks
 * held by other sessions are never reported. 'session' is not an entity type; it only names a
 * cache tag.
 */
final class SessionsTable implements EntityTableViewInterface
{
	/**
	 * {@inheritdoc}
	 */
	public static function tables(): array
	{
		return ['sessions' => 'session'];
	}

	/**
	 * {@inheritdoc}
	 */
	public static function select(Connection $db, string $table): SelectInterface
	{
		$select = $db->select('users_field_data', 'u');
		$select->addExpression('NULL', 'sid');
		$select->addExpression('NULL', 'uid');
		$select->where('1 = 0');
		return $select;
	}
}

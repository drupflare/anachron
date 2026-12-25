<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database\EntityTable;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupflare\Anachron\Drupal\Database\EntityTableViewInterface;

/**
 * The Drupal 7 users table: one row per account, in its default language.
 *
 * Drupal 11 keeps the name, mail and dates in users_field_data and the picture in a field table.
 * It has no theme, signature or data column, so those read as empty. The language column reads the
 * account's preferred language, and the picture column reads the file ID or 0.
 */
final class UsersTable implements EntityTableViewInterface
{
	/**
	 * {@inheritdoc}
	 */
	public static function tables(): array
	{
		return ['users' => 'user'];
	}

	/**
	 * {@inheritdoc}
	 */
	public static function select(Connection $db, string $table): SelectInterface
	{
		$select = $db->select('users_field_data', 'ufd');
		$select->addField('ufd', 'uid');
		$select->addField('ufd', 'name');
		$select->addField('ufd', 'pass');
		$select->addField('ufd', 'mail');
		$select->addExpression("''", 'theme');
		$select->addExpression("''", 'signature');
		$select->addExpression('NULL', 'signature_format');
		$select->addField('ufd', 'created');
		$select->addField('ufd', 'access');
		$select->addField('ufd', 'login');
		$select->addField('ufd', 'status');
		$select->addField('ufd', 'timezone');
		$select->addField('ufd', 'preferred_langcode', 'language');
		if ($db->schema()->tableExists('user__user_picture')) {
			$select->leftJoin(
				'user__user_picture',
				'uup',
				'uup.entity_id = ufd.uid AND uup.deleted = 0',
			);
			$select->addExpression('COALESCE(uup.user_picture_target_id, 0)', 'picture');
		} else {
			$select->addExpression('0', 'picture');
		}
		$select->addField('ufd', 'init');
		$select->addExpression('NULL', 'data');
		$select->innerJoin('users', 'u', 'u.uid = ufd.uid');
		$select->addField('u', 'uuid');
		$select->where('ufd.default_langcode = 1');
		return $select;
	}
}

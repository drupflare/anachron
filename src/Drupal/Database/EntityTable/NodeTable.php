<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database\EntityTable;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupflare\Anachron\Drupal\Database\EntityTableViewInterface;

/**
 * The Drupal 7 node table: one row per node, in its default language.
 *
 * Drupal 11 keeps the title, owner, status and dates in node_field_data, with a row per
 * translation. The comment column is a field in Drupal 11, so it reads 2 (open); tnid and
 * translate read 0 because Drupal 11 has no translation sets.
 */
final class NodeTable implements EntityTableViewInterface
{
	/**
	 * {@inheritdoc}
	 */
	public static function tables(): array
	{
		return ['node' => 'node'];
	}

	/**
	 * {@inheritdoc}
	 */
	public static function select(Connection $db, string $table): SelectInterface
	{
		$select = $db->select('node_field_data', 'nfd');
		$select->addField('nfd', 'nid');
		$select->addField('nfd', 'vid');
		$select->addField('nfd', 'type');
		$select->addField('nfd', 'langcode', 'language');
		$select->addField('nfd', 'title');
		$select->addField('nfd', 'uid');
		$select->addField('nfd', 'status');
		$select->addField('nfd', 'created');
		$select->addField('nfd', 'changed');
		$select->addExpression('2', 'comment');
		$select->addField('nfd', 'promote');
		$select->addField('nfd', 'sticky');
		$select->addExpression('0', 'tnid');
		$select->addExpression('0', 'translate');
		// the uuid module adds these columns to the Drupal 7 tables
		$select->innerJoin('node', 'n', 'n.nid = nfd.nid');
		$select->addField('n', 'uuid');
		$select->where('nfd.default_langcode = 1');
		return $select;
	}
}

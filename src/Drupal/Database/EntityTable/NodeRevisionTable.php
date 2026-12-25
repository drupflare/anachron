<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database\EntityTable;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupflare\Anachron\Drupal\Database\EntityTableViewInterface;

/**
 * The Drupal 7 node_revision table: one row per node revision, in its default language.
 *
 * Drupal 11 keeps the revision author, time and log in node_revision, and the title, status,
 * promote and sticky flags of each revision in node_field_revision. The comment column is a field
 * in Drupal 11, so it reads 2 (open), as NodeTable does.
 */
final class NodeRevisionTable implements EntityTableViewInterface
{
	/**
	 * {@inheritdoc}
	 */
	public static function tables(): array
	{
		return ['node_revision' => 'node'];
	}

	/**
	 * {@inheritdoc}
	 */
	public static function select(Connection $db, string $table): SelectInterface
	{
		$select = $db->select('node_revision', 'nr');
		$select->innerJoin(
			'node_field_revision',
			'nfr',
			'nfr.nid = nr.nid AND nfr.vid = nr.vid AND nfr.default_langcode = 1',
		);
		$select->addField('nr', 'nid');
		$select->addField('nr', 'vid');
		$select->addField('nr', 'revision_uid', 'uid');
		$select->addField('nfr', 'title');
		$select->addField('nr', 'revision_log', 'log');
		$select->addField('nr', 'revision_timestamp', 'timestamp');
		$select->addField('nfr', 'status');
		$select->addExpression('2', 'comment');
		$select->addField('nfr', 'promote');
		$select->addField('nfr', 'sticky');
		$select->addExpression("''", 'vuuid');
		return $select;
	}
}

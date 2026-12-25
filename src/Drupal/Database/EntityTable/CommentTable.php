<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database\EntityTable;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupflare\Anachron\Drupal\Database\EntityTableViewInterface;

/**
 * The Drupal 7 comment and node_comment_statistics tables, for comments on nodes.
 *
 * Drupal 11 keeps a comment's node in entity_id, with a row per translation in
 * comment_field_data, and its counts in comment_entity_statistics, which has a row per comment
 * field on each entity. A node with two comment fields therefore has two node_comment_statistics
 * rows, where Drupal 7 had one.
 */
final class CommentTable implements EntityTableViewInterface
{
	/**
	 * {@inheritdoc}
	 */
	public static function tables(): array
	{
		return ['comment' => 'comment', 'node_comment_statistics' => 'comment'];
	}

	/**
	 * {@inheritdoc}
	 */
	public static function select(Connection $db, string $table): SelectInterface
	{
		return $table === 'comment' ? self::comments($db) : self::statistics($db);
	}

	/**
	 * Builds the comment table: one row per comment on a node, in its default language.
	 */
	private static function comments(Connection $db): SelectInterface
	{
		$select = $db->select('comment_field_data', 'cfd');
		$select->addField('cfd', 'cid');
		$select->addField('cfd', 'pid');
		$select->addField('cfd', 'entity_id', 'nid');
		$select->addField('cfd', 'uid');
		$select->addField('cfd', 'subject');
		$select->addField('cfd', 'hostname');
		$select->addField('cfd', 'created');
		$select->addField('cfd', 'changed');
		$select->addField('cfd', 'status');
		$select->addField('cfd', 'thread');
		$select->addField('cfd', 'name');
		$select->addField('cfd', 'mail');
		$select->addField('cfd', 'homepage');
		$select->addField('cfd', 'langcode', 'language');
		$select->innerJoin('comment', 'c', 'c.cid = cfd.cid');
		$select->addField('c', 'uuid');
		$select->where("cfd.entity_type = 'node' AND cfd.default_langcode = 1");
		return $select;
	}

	/**
	 * Builds the node comment statistics table: one row per node and comment field.
	 */
	private static function statistics(Connection $db): SelectInterface
	{
		$select = $db->select('comment_entity_statistics', 'ces');
		$select->addField('ces', 'entity_id', 'nid');
		$select->addField('ces', 'cid');
		$select->addField('ces', 'last_comment_timestamp');
		$select->addField('ces', 'last_comment_name');
		$select->addField('ces', 'last_comment_uid');
		$select->addField('ces', 'comment_count');
		$select->where("ces.entity_type = 'node'");
		return $select;
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

use Drupal\comment\Entity\Comment;
use Drupal\comment\Entity\CommentType;
use Drupal\comment\Plugin\Field\FieldType\CommentItemInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class RevisionTablesTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'comment'];

	private int $nid;

	private int $uid;

	private int $otherUid;

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installEntitySchema('node');
		$this->installSchema('node', ['node_access']);
		$this->installEntitySchema('comment');
		$this->installSchema('comment', ['comment_entity_statistics']);
		$this->installConfig(['node', 'comment']);
		\Drupal::state()->set('comment.maintain_entity_statistics', true);
		NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
		CommentType::create([
			'id' => 'comment',
			'label' => 'Comment',
			'target_entity_type_id' => 'node',
		])->save();
		FieldStorageConfig::create([
			'entity_type' => 'node',
			'field_name' => 'comment',
			'type' => 'comment',
			'settings' => ['comment_type' => 'comment'],
		])->save();
		FieldConfig::create([
			'entity_type' => 'node',
			'bundle' => 'page',
			'field_name' => 'comment',
			'label' => 'Comments',
			'default_value' => [['status' => CommentItemInterface::OPEN]],
		])->save();

		$author = User::create(['name' => 'alice', 'mail' => 'alice@example.com', 'status' => 1]);
		$author->save();
		$editor = User::create(['name' => 'bob', 'mail' => 'bob@example.com', 'status' => 1]);
		$editor->save();
		$this->uid = (int) $author->id();
		$this->otherUid = (int) $editor->id();

		$node = Node::create([
			'type' => 'page',
			'title' => 'First',
			'uid' => $this->uid,
			'status' => 1,
			'promote' => 1,
		]);
		$node->save();
		$this->nid = (int) $node->id();
	}

	public function testARevisionSaveAddsASecondRevisionRow(): void
	{
		$node = Node::load($this->nid);
		$node->setNewRevision(true);
		$node->setRevisionUserId($this->otherUid);
		$node->setRevisionLogMessage('Second pass');
		$node->setTitle('Second');
		$node->save();

		$rows = db_query(
			'SELECT nid, vid, uid, title, log, timestamp, status, comment, promote, sticky FROM {node_revision} WHERE nid = :nid ORDER BY vid',
			[':nid' => $this->nid],
		)->fetchAll();

		self::assertCount(2, $rows);
		self::assertSame('First', $rows[0]->title);
		self::assertSame($this->uid, (int) $rows[0]->uid);
		self::assertSame('Second', $rows[1]->title);
		self::assertSame($this->otherUid, (int) $rows[1]->uid);
		self::assertSame('Second pass', $rows[1]->log);
		self::assertSame((int) $node->getRevisionId(), (int) $rows[1]->vid);
		self::assertGreaterThan((int) $rows[0]->vid, (int) $rows[1]->vid);
		self::assertSame(1, (int) $rows[1]->status);
		self::assertSame(2, (int) $rows[1]->comment);
		self::assertSame(1, (int) $rows[1]->promote);
		self::assertSame(0, (int) $rows[1]->sticky);
	}

	public function testARevisionJoinsToTheNodeOnItsVid(): void
	{
		$node = Node::load($this->nid);
		$node->setNewRevision(true);
		$node->setRevisionUserId($this->otherUid);
		$node->setTitle('Second');
		$node->save();

		$row = db_query(
			'SELECT nr.vid, nr.uid, n.title FROM {node_revision} nr INNER JOIN {node} n ON n.vid = nr.vid WHERE nr.nid = :nid',
			[':nid' => $this->nid],
		)->fetchObject();

		self::assertSame('Second', $row->title);
		self::assertSame($this->otherUid, (int) $row->uid);
		self::assertSame((int) $node->getRevisionId(), (int) $row->vid);
	}

	public function testACommentReadsThroughTheCommentTable(): void
	{
		$comment = Comment::create([
			'entity_type' => 'node',
			'entity_id' => $this->nid,
			'field_name' => 'comment',
			'comment_type' => 'comment',
			'subject' => 'Hello',
			'uid' => $this->otherUid,
			'status' => 1,
		]);
		$comment->save();

		$row = db_query(
			'SELECT cid, pid, nid, uid, subject, status, thread, language FROM {comment} WHERE nid = :nid',
			[':nid' => $this->nid],
		)->fetchObject();

		self::assertSame((int) $comment->id(), (int) $row->cid);
		self::assertSame(0, (int) $row->pid);
		self::assertSame($this->nid, (int) $row->nid);
		self::assertSame($this->otherUid, (int) $row->uid);
		self::assertSame('Hello', $row->subject);
		self::assertSame(1, (int) $row->status);
		self::assertNotEmpty($row->language);
	}

	public function testTheStatisticsRowCountsTheComment(): void
	{
		$comment = Comment::create([
			'entity_type' => 'node',
			'entity_id' => $this->nid,
			'field_name' => 'comment',
			'comment_type' => 'comment',
			'subject' => 'Hello',
			'uid' => $this->otherUid,
			'status' => 1,
		]);
		$comment->save();

		$row = db_query(
			'SELECT nid, cid, last_comment_timestamp, last_comment_uid, comment_count FROM {node_comment_statistics} WHERE nid = :nid',
			[':nid' => $this->nid],
		)->fetchObject();

		self::assertSame($this->nid, (int) $row->nid);
		self::assertSame((int) $comment->id(), (int) $row->cid);
		self::assertSame($this->otherUid, (int) $row->last_comment_uid);
		self::assertSame(1, (int) $row->comment_count);
	}
}

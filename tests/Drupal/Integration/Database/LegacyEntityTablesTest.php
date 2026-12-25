<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class LegacyEntityTablesTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node'];

	private int $nid;

	private int $uid;

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installEntitySchema('node');
		$this->installConfig(['node']);
		NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
		$user = User::create(['name' => 'alice', 'mail' => 'alice@example.com', 'status' => 1]);
		$user->save();
		$node = Node::create([
			'type' => 'page',
			'title' => 'About us',
			'uid' => $user->id(),
			'status' => 1,
			'promote' => 1,
		]);
		$node->save();
		$this->nid = (int) $node->id();
		$this->uid = (int) $user->id();
	}

	public function testARawQueryReadsTheDrupalSevenNodeColumns(): void
	{
		$row = db_query(
			'SELECT nid, vid, type, language, title, uid, status, promote, sticky, tnid FROM {node} WHERE nid = :nid',
			[':nid' => $this->nid],
		)->fetchObject();

		self::assertSame('About us', $row->title);
		self::assertSame('page', $row->type);
		self::assertSame($this->uid, (int) $row->uid);
		self::assertSame(1, (int) $row->status);
		self::assertSame(1, (int) $row->promote);
		self::assertSame(0, (int) $row->tnid);
		self::assertNotEmpty($row->vid);
	}

	public function testTheUuidColumnTheUuidModuleAddsIsServed(): void
	{
		$row = db_query(
			'SELECT n.uuid, u.uuid AS user_uuid FROM {node} n INNER JOIN {users} u ON u.uid = n.uid ' .
				'WHERE n.nid = :nid',
			[':nid' => $this->nid],
		)->fetchObject();

		self::assertSame(Node::load($this->nid)->uuid(), $row->uuid);
		self::assertSame(User::load($this->uid)->uuid(), $row->user_uuid);
		$vuuid = db_query('SELECT vuuid FROM {node_revision} WHERE nid = :nid', [
			':nid' => $this->nid,
		]);
		self::assertSame('', $vuuid->fetchField());
	}

	public function testARawJoinKeepsTheAliasesTheQueryGave(): void
	{
		$row = db_query(
			'SELECT n.title, u.name, u.mail FROM {node} n INNER JOIN {users} u ON u.uid = n.uid WHERE n.nid = :nid',
			[':nid' => $this->nid],
		)->fetchObject();

		self::assertSame('About us', $row->title);
		self::assertSame('alice', $row->name);
		self::assertSame('alice@example.com', $row->mail);
	}

	public function testASessionsJoinFindsNoOtherSessionBecauseDrupalElevenKeepsNoRows(): void
	{
		$rows = db_query(
			'SELECT n.nid FROM {node} n INNER JOIN {sessions} s ON n.uid = s.uid WHERE s.sid <> :sid',
			[':sid' => 'other'],
		)->fetchAll();

		self::assertSame([], $rows);
	}

	public function testABuilderReadsAndJoinsTheViews(): void
	{
		$query = db_select('node', 'n');
		$query->join('users', 'u', 'u.uid = n.uid');
		$query->fields('n', ['nid', 'title']);
		$query->fields('u', ['name']);
		$query->condition('n.status', 1);

		$row = $query->execute()->fetchObject();

		self::assertSame($this->nid, (int) $row->nid);
		self::assertSame('alice', $row->name);
		self::assertSame(1, (int) db_select('node')->countQuery()->execute()->fetchField());
	}

	public function testAUserRowHasTheDrupalSevenColumns(): void
	{
		$row = db_query(
			'SELECT uid, name, mail, theme, signature, status, language, picture, data FROM {users} WHERE uid = :uid',
			[':uid' => $this->uid],
		)->fetchObject();

		self::assertSame('alice', $row->name);
		self::assertSame('', $row->theme);
		self::assertSame('', $row->signature);
		self::assertSame(1, (int) $row->status);
		self::assertSame(0, (int) $row->picture);
		self::assertNull($row->data);
		self::assertNotEmpty($row->language);
	}

	public function testARawWriteWithPlaceholdersReachesTheEntities(): void
	{
		$this->installSchema('node', ['node_access']);

		$changed = db_query('UPDATE {node} SET status = :s WHERE nid = :n', [
			':s' => 0,
			':n' => $this->nid,
		]);

		self::assertSame(1, $changed->rowCount());
		self::assertFalse(Node::load($this->nid)->isPublished());
	}

	public function testAWriteGoesThroughTheEntities(): void
	{
		$this->installSchema('node', ['node_access']);
		CompatibilityRecord::reset();

		$builder = db_update('node')
			->fields(['status' => 0])
			->condition('nid', $this->nid);
		self::assertSame(1, $builder->execute());
		self::assertFalse(Node::load($this->nid)->isPublished());

		self::assertSame(1, db_query('UPDATE {node} SET status = 1')->rowCount());
		self::assertTrue(Node::load($this->nid)->isPublished());
		self::assertNotContains(
			CompatibilityRecord::REFUSED,
			array_column(CompatibilityRecord::all(), 'outcome'),
		);
	}
}

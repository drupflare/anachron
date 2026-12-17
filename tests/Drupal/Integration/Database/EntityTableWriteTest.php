<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

use Drupal\Core\Database\Query\Merge;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use Drupflare\Anachron\Drupal\Database\EntityTable\EntityTableWrite;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class EntityTableWriteTest extends IntegrationTestCase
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
		$this->installSchema('node', ['node_access']);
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

	public function testAnUpdateByConditionChangesTheNodeTitle(): void
	{
		$changed = db_update('node')
			->fields(['title' => 'Renamed'])
			->condition('nid', $this->nid)
			->execute();

		self::assertSame(1, $changed);
		self::assertSame('Renamed', Node::load($this->nid)->getTitle());
		self::assertSame(
			'Renamed',
			(string) db_query('SELECT title FROM {node} WHERE nid = :nid', [
				':nid' => $this->nid,
			])->fetchField(),
		);
	}

	public function testADeleteByConditionRemovesTheNode(): void
	{
		self::assertSame(1, db_delete('node')->condition('nid', $this->nid)->execute());
		self::assertNull(Node::load($this->nid));
	}

	public function testAnInsertCreatesTheNodeAndReturnsItsId(): void
	{
		$nid = db_insert('node')
			->fields(['type', 'title', 'uid', 'status'])
			->values(['page', 'Inserted', $this->uid, 1])
			->execute();

		self::assertSame('Inserted', Node::load($nid)->getTitle());
	}

	public function testAMergeUpdatesAMatchingRowAndInsertsOtherwise(): void
	{
		$updated = db_merge('node')
			->key('title', 'About us')
			->fields(['promote' => 0])
			->execute();
		self::assertSame(Merge::STATUS_UPDATE, $updated);
		self::assertFalse(Node::load($this->nid)->isPromoted());

		$inserted = db_merge('node')
			->key('title', 'Merged in')
			->insertFields(['type' => 'page', 'uid' => $this->uid, 'status' => 1])
			->execute();
		self::assertSame(Merge::STATUS_INSERT, $inserted);
		self::assertSame(
			1,
			(int) db_query('SELECT COUNT(*) FROM {node} WHERE title = :title', [
				':title' => 'Merged in',
			])->fetchField(),
		);
	}

	public function testAColumnWithNoFieldIsRefusedAndTheRestApplies(): void
	{
		CompatibilityRecord::reset();

		$changed = db_update('node')
			->fields(['type' => 'article', 'title' => 'Still a page'])
			->condition('nid', $this->nid)
			->execute();

		self::assertSame(1, $changed);
		self::assertSame('page', Node::load($this->nid)->bundle());
		self::assertSame('Still a page', Node::load($this->nid)->getTitle());
		self::assertContains(
			CompatibilityRecord::REFUSED,
			array_column(CompatibilityRecord::all(), 'outcome'),
		);
	}

	public function testATruncateIsRefusedAndChangesNothing(): void
	{
		self::assertSame(0, db_truncate('node')->execute());
		self::assertNotNull(Node::load($this->nid));
	}

	public function testARawUpdateGoesThroughTheEntity(): void
	{
		self::assertSame(
			1,
			EntityTableWrite::raw('UPDATE {node} SET status = 0 WHERE nid = :nid', [
				':nid' => $this->nid,
			]),
		);
		self::assertFalse(Node::load($this->nid)->isPublished());
	}

	public function testADbQueryRawUpdateCountsTheEntitiesChanged(): void
	{
		self::assertSame(
			1,
			db_query('UPDATE {node} SET status = 0 WHERE nid = :nid', [
				':nid' => $this->nid,
			])->rowCount(),
		);
		self::assertFalse(Node::load($this->nid)->isPublished());
	}

	public function testAnUnsupportedRawShapeIsRefusedAndChangesNothing(): void
	{
		CompatibilityRecord::reset();

		self::assertSame(
			0,
			EntityTableWrite::raw('UPDATE {node} SET status = status + 1 WHERE nid = :nid', [
				':nid' => $this->nid,
			]),
		);
		self::assertTrue(Node::load($this->nid)->isPublished());
		self::assertContains(
			CompatibilityRecord::REFUSED,
			array_column(CompatibilityRecord::all(), 'outcome'),
		);
	}

	public function testAUserUpdateChangesTheAccountMail(): void
	{
		$changed = db_update('users')
			->fields(['mail' => 'alice@example.org'])
			->condition('uid', $this->uid)
			->execute();

		self::assertSame(1, $changed);
		self::assertSame('alice@example.org', User::load($this->uid)->getEmail());
	}

	public function testAPlainPasswordIsRefusedAndNotWritten(): void
	{
		CompatibilityRecord::reset();
		$before = User::load($this->uid)->getPassword();

		$changed = db_update('users')
			->fields(['pass' => 'plain text'])
			->condition('uid', $this->uid)
			->execute();

		self::assertSame(0, $changed);
		self::assertSame($before, User::load($this->uid)->getPassword());
		self::assertContains(
			CompatibilityRecord::REFUSED,
			array_column(CompatibilityRecord::all(), 'outcome'),
		);
	}

	public function testAHashedPasswordIsWritten(): void
	{
		$hash = user_hash_password('secret');

		$changed = db_update('users')
			->fields(['pass' => $hash])
			->condition('uid', $this->uid)
			->execute();

		self::assertSame(1, $changed);
		self::assertSame($hash, User::load($this->uid)->getPassword());
	}
}

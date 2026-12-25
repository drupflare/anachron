<?php

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

use Drupal\Core\Database\Query\Merge;
use Drupal\Core\Database\RowCountException;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\KernelTests\KernelTestBase;
use Drupflare\Anachron\Drupal\Extension\LegacyAddIndexRewriter;
use PHPUnit\Framework\Attributes\DataProvider;

class DbTest extends KernelTestBase
{
	protected const TABLE_NAME = 'test_table';

	public function setUp(): void
	{
		parent::setUp();
		$database = $this->container->get('database');
		$database->schema()->createTable(self::TABLE_NAME, $this->schemaForTestTable());
		$database
			->insert(self::TABLE_NAME)
			->fields(['sample' => 'foo'])
			->execute();
		$database
			->insert(self::TABLE_NAME)
			->fields(['sample' => 'bar'])
			->execute();
		$database
			->insert(self::TABLE_NAME)
			->fields(['sample' => 'baz'])
			->execute();
	}

	public function testDbTransactionWithNoNameStartsATransaction(): void
	{
		$transaction = db_transaction();

		self::assertTrue($this->container->get('database')->inTransaction());
		unset($transaction);
		self::assertFalse($this->container->get('database')->inTransaction());
	}

	public function testAnArrayConditionWithNoOperatorIsAnInCondition(): void
	{
		$rows = db_select(self::TABLE_NAME, 't')
			->fields('t', ['sample'])
			->condition('sample', ['foo', 'bar'])
			->execute()
			->fetchCol();
		self::assertEquals(['foo', 'bar'], $rows);

		$or = db_or()
			->condition('sample', ['baz'])
			->condition('id', 1);
		self::assertCount(
			2,
			db_select(self::TABLE_NAME, 't')
				->fields('t', ['id'])
				->condition($or)
				->execute()
				->fetchAll(),
		);

		db_delete(self::TABLE_NAME)
			->condition('sample', ['foo', 'baz'])
			->execute();
		self::assertEquals(['bar'], db_query('SELECT sample FROM {test_table}')->fetchCol());
	}

	public function testDbQueryCountsRowsOfAWrite(): void
	{
		self::assertSame(
			2,
			db_query('UPDATE {test_table} SET sample = :s WHERE sample <> :k', [
				':s' => 'x',
				':k' => 'foo',
			])->rowCount(),
		);
		self::assertSame(
			1,
			db_query('DELETE FROM {test_table} WHERE sample = :s', [':s' => 'foo'])->rowCount(),
		);
	}

	public function testSelectReportsItsRowCountAndStillReads(): void
	{
		$statement = db_select(self::TABLE_NAME, 't')
			->fields('t', ['sample'])
			->orderBy('id')
			->execute();
		self::assertSame(3, $statement->rowCount());
		self::assertSame(['foo', 'bar', 'baz'], $statement->fetchCol());
		self::assertSame(
			0,
			db_select(self::TABLE_NAME, 't')
				->fields('t', ['sample'])
				->condition('sample', 'none')
				->execute()
				->rowCount(),
		);
	}

	public function testSelectReportsItsRowCountBeforeAndAfterReading(): void
	{
		$result = db_query('SELECT sample FROM {test_table} ORDER BY id');
		self::assertSame(3, $result->rowCount());
		self::assertSame(3, $result->rowCount());
		self::assertSame(['foo', 'bar', 'baz'], $result->fetchCol());

		$rows = [];
		foreach (db_query('SELECT sample FROM {test_table} ORDER BY id') as $row) {
			$rows[] = $row->sample;
		}
		self::assertSame(['foo', 'bar', 'baz'], $rows);
	}

	public function testSelectRowCountReplaysTheRowsInTheFetchModeSet(): void
	{
		$result = db_query('SELECT id, sample FROM {test_table} ORDER BY id');
		$result->setFetchMode(FetchAs::Associative);
		self::assertSame(3, $result->rowCount());
		$row = $result->fetchAssoc();
		self::assertEquals(1, $row['id']);
		self::assertSame('foo', $row['sample']);
	}

	public function testSelectRowCountAfterARowWasReadIsRefused(): void
	{
		$result = db_query('SELECT sample FROM {test_table} ORDER BY id');
		self::assertSame('foo', $result->fetchField());
		$this->expectException(RowCountException::class);
		$result->rowCount();
	}

	public function testDbQueryRangeCountsTheRowsInTheRange(): void
	{
		$result = db_query_range('SELECT sample FROM {test_table} ORDER BY id', 0, 2);
		self::assertSame(2, $result->rowCount());
		self::assertSame(['foo', 'bar'], $result->fetchCol());
	}

	public function testDbQuery(): void
	{
		$result = db_query('SELECT sample FROM {test_table}')->fetchAll();
		self::assertEquals(
			[
				(object) ['sample' => 'foo'],
				(object) ['sample' => 'bar'],
				(object) ['sample' => 'baz'],
			],
			$result,
		);
	}

	public function testDbQueryExpandsAnArrayPlaceholderTheDrupalSevenWay(): void
	{
		$result = db_query('SELECT sample FROM {test_table} WHERE sample IN (:names) ORDER BY id', [
			':names' => ['foo', 'baz'],
		])->fetchCol();
		self::assertSame(['foo', 'baz'], $result);

		$range = db_query_range(
			'SELECT sample FROM {test_table} WHERE sample IN (:names) ORDER BY id',
			0,
			1,
			[':names' => ['bar', 'baz']],
		)->fetchCol();
		self::assertSame(['bar'], $range);
	}

	#[DataProvider('dbDeleteData')]
	public function testDbDelete(int $expectedCount, array $conditions): void
	{
		$database = $this->container->get('database');
		$beforeCount = $database->select(self::TABLE_NAME)->countQuery()->execute()->fetchField();
		self::assertEquals(3, $beforeCount);
		$db_delete = db_delete(self::TABLE_NAME);
		foreach ($conditions as $condition) {
			$db_delete->condition($condition[0], $condition[1] ?? null, $condition[2] ?? '=');
		}
		$db_delete->execute();
		$afterCount = $database->select(self::TABLE_NAME)->countQuery()->execute()->fetchField();
		self::assertEquals($expectedCount, $afterCount);
	}

	public static function dbDeleteData()
	{
		yield [0, []];
		yield [1, [['sample', 'foo', '<>']]];
		yield [2, [['sample', 'bar', '=']]];
	}

	public function testDbSelect(): void
	{
		$one = db_select(self::TABLE_NAME, 't')
			->fields('t', ['sample'])
			->execute()
			->fetchAll();
		self::assertEquals(
			[
				(object) ['sample' => 'foo'],
				(object) ['sample' => 'bar'],
				(object) ['sample' => 'baz'],
			],
			$one,
		);
		$two = db_select(self::TABLE_NAME, 't')
			->fields('t', ['sample'])
			->orderBy('id', 'DESC')
			->execute()
			->fetchAll();
		self::assertEquals(
			[
				(object) ['sample' => 'baz'],
				(object) ['sample' => 'bar'],
				(object) ['sample' => 'foo'],
			],
			$two,
		);
		$three = db_select(self::TABLE_NAME, 't')
			->fields('t', ['sample'])
			->condition('sample', 'foo')
			->execute()
			->fetchAll();
		self::assertEquals([(object) ['sample' => 'foo']], $three);
	}

	public function testTheDrupalSevenExtenderNamesPageAndSort(): void
	{
		$page = db_select(self::TABLE_NAME, 't')
			->fields('t', ['sample'])
			->extend('PagerDefault')
			->limit(2)
			->orderBy('id', 'DESC')
			->execute()
			->fetchCol();
		self::assertSame(['baz', 'bar'], $page);

		$header = [['data' => 'Sample', 'field' => 'sample', 'sort' => 'asc']];
		$sorted = db_select(self::TABLE_NAME, 't')
			->fields('t', ['sample'])
			->extend('TableSort')
			->orderByHeader($header)
			->execute()
			->fetchCol();
		self::assertSame(['bar', 'baz', 'foo'], $sorted);
	}

	public function testDbSelectWithTarget(): void
	{
		$one = db_select(self::TABLE_NAME, 't', ['target' => 'replica'])
			->fields('t', ['sample'])
			->execute()
			->fetchAll();
		self::assertEquals(
			[
				(object) ['sample' => 'foo'],
				(object) ['sample' => 'bar'],
				(object) ['sample' => 'baz'],
			],
			$one,
		);
	}

	public function testDbLike(): void
	{
		$query = db_select(self::TABLE_NAME, 't')
			->fields('t', ['sample'])
			->condition('sample', db_like('ba') . '%', 'LIKE')
			->execute()
			->fetchAll();
		self::assertEquals([(object) ['sample' => 'bar'], (object) ['sample' => 'baz']], $query);
	}

	public function testDbAnd(): void
	{
		$query = db_select(self::TABLE_NAME, 't')
			->fields('t', ['sample'])
			->condition(
				db_and()->condition('sample', 'foo', '<>')->condition('sample', 'bar', '<>'),
			)
			->execute()
			->fetchAll();
		self::assertEquals([(object) ['sample' => 'baz']], $query);
	}

	public function testDbTableExists(): void
	{
		self::assertTrue(db_table_exists(self::TABLE_NAME));
		self::assertFalse(db_table_exists('non_existent_table'));
	}

	public function testDbAddIndexAndDbDropIndexChangeTheTable(): void
	{
		db_add_index(self::TABLE_NAME, 'sample_idx', ['sample']);
		self::assertTrue(db_index_exists(self::TABLE_NAME, 'sample_idx'));

		self::assertTrue(db_drop_index(self::TABLE_NAME, 'sample_idx'));
		self::assertFalse(db_index_exists(self::TABLE_NAME, 'sample_idx'));
	}

	public function testD7ThreeArgumentSchemaAddIndexAddsAnIndex(): void
	{
		$schema = $this->container->get('database')->schema();
		$code = (new LegacyAddIndexRewriter())->rewrite(
			'<?php $schema->addIndex(self::TABLE_NAME, "d7_idx", ["sample"]);',
		);
		// the source is a literal in this test, so eval only runs the rewritten call
		eval(substr($code, strlen('<?php')));
		self::assertTrue($schema->indexExists(self::TABLE_NAME, 'd7_idx'));
	}

	public function testDbUniqueKeysAndFieldsChangeTheTable(): void
	{
		db_add_unique_key(self::TABLE_NAME, 'sample_uq', ['sample']);
		self::assertTrue(db_index_exists(self::TABLE_NAME, 'sample_uq'));
		self::assertTrue(db_drop_unique_key(self::TABLE_NAME, 'sample_uq'));
		self::assertFalse(db_index_exists(self::TABLE_NAME, 'sample_uq'));

		db_add_field(self::TABLE_NAME, 'extra', ['type' => 'int', 'not null' => false]);
		self::assertTrue(db_field_exists(self::TABLE_NAME, 'extra'));
		self::assertTrue(db_drop_field(self::TABLE_NAME, 'extra'));
		self::assertFalse(db_field_exists(self::TABLE_NAME, 'extra'));
	}

	public function testDbCreateRenameFindAndDropTable(): void
	{
		db_create_table('created_table', $this->schemaForTestTable());
		self::assertTrue(db_table_exists('created_table'));
		self::assertSame(['created_table'], array_values(db_find_tables('created%')));

		db_rename_table('created_table', 'renamed_table');
		self::assertFalse(db_table_exists('created_table'));
		self::assertTrue(db_table_exists('renamed_table'));

		self::assertTrue(db_drop_table('renamed_table'));
		self::assertFalse(db_table_exists('renamed_table'));
	}

	public function testDbMergeTakesTheWholeKeyArrayTheDrupalSevenWay(): void
	{
		db_add_field(self::TABLE_NAME, 'extra', ['type' => 'int', 'not null' => false]);

		$updated = db_merge(self::TABLE_NAME)
			->key(['sample' => 'foo'])
			->fields(['extra' => 5])
			->execute();
		$inserted = db_merge(self::TABLE_NAME)
			->key(['sample' => 'qux'])
			->fields(['extra' => 7])
			->execute();

		self::assertSame(Merge::STATUS_UPDATE, $updated);
		self::assertSame(Merge::STATUS_INSERT, $inserted);
		$extras = db_query(
			'SELECT sample, extra FROM {test_table} WHERE extra IS NOT NULL',
		)->fetchAllKeyed();
		self::assertEquals(['foo' => 5, 'qux' => 7], $extras);
	}

	public function testDbDriverNamesTheDatabaseTypeADrupalSevenModuleBranchesOn(): void
	{
		self::assertContains(db_driver(), ['mysql', 'pgsql', 'sqlite']);
	}

	protected function schemaForTestTable(): array
	{
		return [
			'fields' => [
				'id' => [
					'type' => 'serial',
					'unsigned' => true,
					'not null' => true,
				],
				'sample' => [
					'type' => 'varchar',
					'not null' => false,
					'default' => '',
				],
			],
		];
	}
}

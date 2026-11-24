<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Cache;

use Drupflare\Anachron\Drupal\Cache\LegacyCacheCollector;
use Drupflare\Anachron\Drupal\Cache\QueryTables;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueryTablesTest extends TestCase
{
	/**
	 * @return array<string, array{string, list<string>}>
	 */
	public static function readable(): array
	{
		return [
			'one table' => ['SELECT nid FROM {node} WHERE nid = :nid', ['node']],
			'join' => [
				'SELECT n.nid FROM {node} n INNER JOIN {users} u ON u.uid = n.uid LEFT JOIN {term_node} t ON t.nid = n.nid',
				['node', 'users', 'term_node'],
			],
			'subselect' => [
				'SELECT * FROM (SELECT uid FROM {users} WHERE status = 1) x WHERE EXISTS (SELECT 1 FROM {sessions} s)',
				['users', 'sessions'],
			],
			'insert select' => ['INSERT INTO {a} (x) SELECT x FROM {b} WHERE y = 1', ['a', 'b']],
			'update' => ["UPDATE {system} SET weight = 20 WHERE name = 'm'", ['system']],
			'delete' => ['DELETE FROM {cache_t} WHERE cid LIKE :c', ['cache_t']],
			'no table' => ['SELECT 1', []],
			'same table twice' => ['SELECT * FROM {a} x JOIN {a} y ON x.i = y.p', ['a']],
		];
	}

	/**
	 * @param list<string> $expected
	 */
	#[DataProvider('readable')]
	public function testTablesComeFromTheBraces(string $sql, array $expected): void
	{
		self::assertSame($expected, QueryTables::tables($sql));
	}

	#[DataProvider('unreadable')]
	public function testATableOutsideBracesCannotBeNamed(string $sql): void
	{
		self::assertNull(QueryTables::tables($sql));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function unreadable(): array
	{
		return [
			'from' => ['SELECT * FROM node'],
			'join' => ['SELECT * FROM {a} JOIN b ON 1 = 1'],
			'insert' => ['INSERT INTO t (a) VALUES (1)'],
			'update' => ['UPDATE t SET a = 1'],
		];
	}

	public function testWritesAreTold(): void
	{
		self::assertTrue(QueryTables::isWrite(' update {a} set b = 1'));
		self::assertTrue(QueryTables::isWrite('DELETE FROM {a}'));
		self::assertFalse(QueryTables::isWrite('SELECT * FROM {a}'));
	}

	public function testATagIsHeaderSafeAndBounded(): void
	{
		self::assertSame('legacy:var:a_b', LegacyCacheCollector::tag('legacy:var:', 'a b'));
		$long = LegacyCacheCollector::tag('legacy:cache:', str_repeat('x', 500));
		self::assertLessThan(200, strlen($long));
		self::assertNotSame(
			$long,
			LegacyCacheCollector::tag('legacy:cache:', str_repeat('x', 501)),
		);
	}
}

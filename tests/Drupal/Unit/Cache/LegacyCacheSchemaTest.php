<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Cache;

use Drupflare\Anachron\Drupal\Cache\LegacyCacheSchema;
use PHPUnit\Framework\TestCase;

final class LegacyCacheSchemaTest extends TestCase
{
	public function testADrupalSevenCacheTableGainsTheBackendColumns(): void
	{
		$result = LegacyCacheSchema::withBackendColumns([
			'cache_variable' => self::drupalSevenCacheTable(),
		]);
		$fields = $result['cache_variable']['fields'];

		self::assertSame(
			['cid', 'data', 'expire', 'created', 'serialized', 'tags', 'checksum'],
			array_keys($fields),
		);
		self::assertSame(
			[
				'description' => 'Space-separated list of cache tags for this entry.',
				'type' => 'text',
				'size' => 'big',
				'not null' => false,
			],
			$fields['tags'],
		);
		self::assertSame(
			[
				'description' => 'The tag invalidation checksum when this entry was saved.',
				'type' => 'varchar_ascii',
				'length' => 255,
				'not null' => true,
			],
			$fields['checksum'],
		);
	}

	public function testTheOtherTableKeysAreKept(): void
	{
		$table = self::drupalSevenCacheTable();
		$result = LegacyCacheSchema::withBackendColumns(['cache_variable' => $table]);

		self::assertSame($table['description'], $result['cache_variable']['description']);
		self::assertSame($table['primary key'], $result['cache_variable']['primary key']);
		self::assertSame($table['indexes'], $result['cache_variable']['indexes']);
		self::assertSame($table['fields']['cid'], $result['cache_variable']['fields']['cid']);
	}

	public function testATableThatAlreadyHasTagsIsUnchanged(): void
	{
		$table = self::drupalSevenCacheTable();
		$table['fields']['tags'] = ['type' => 'text'];

		self::assertSame(
			['cache_variable' => $table],
			LegacyCacheSchema::withBackendColumns(['cache_variable' => $table]),
		);
	}

	public function testANonCacheTableIsUnchanged(): void
	{
		$table = [
			'fields' => [
				'cid' => ['type' => 'varchar', 'length' => 255],
				'expire' => ['type' => 'int'],
			],
		];

		self::assertSame(
			['rows' => $table],
			LegacyCacheSchema::withBackendColumns(['rows' => $table]),
		);
	}

	public function testEntriesWithoutFieldsAreUnchanged(): void
	{
		$schema = ['not_a_table' => 'text', 'no_fields' => ['description' => 'none']];

		self::assertSame($schema, LegacyCacheSchema::withBackendColumns($schema));
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function drupalSevenCacheTable(): array
	{
		return [
			'description' => 'Drupal 7 cache.',
			'fields' => [
				'cid' => [
					'type' => 'varchar',
					'length' => 255,
					'not null' => true,
					'default' => '',
				],
				'data' => ['type' => 'blob', 'not null' => false, 'size' => 'big'],
				'expire' => ['type' => 'int', 'not null' => true, 'default' => 0],
				'created' => ['type' => 'int', 'not null' => true, 'default' => 0],
				'serialized' => [
					'type' => 'int',
					'size' => 'small',
					'not null' => true,
					'default' => 0,
				],
			],
			'primary key' => ['cid'],
			'indexes' => ['expire' => ['expire']],
		];
	}
}

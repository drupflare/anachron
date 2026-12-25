<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Cache;

use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class LegacyCacheTableTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['cache_shape_example', 'serial_key_example'];
	}

	protected function setUp(): void
	{
		parent::setUp();
		$this->container->get('module_installer')->install(['cache_shape_example']);
	}

	public function testTheDatabaseBackendWritesAndReadsADrupalSevenCacheTable(): void
	{
		$backend = $this->container->get('cache.backend.database')->get('shape_example');

		$backend->set('key', 'value', time() + 3600, ['node:1']);

		self::assertSame('value', $backend->get('key')->data);
		self::assertTrue(db_field_exists('cache_shape_example', 'tags'));
		self::assertTrue(db_field_exists('cache_shape_example', 'checksum'));
	}

	public function testAFullFlushClearsTheTableADrupalSevenFlushCachesNamed(): void
	{
		$backend = $this->container->get('cache.backend.database')->get('shape_example');
		$backend->set('key', 'value', time() + 3600, []);

		$this->container->get('module_handler')->invokeAll('cache_flush');

		self::assertFalse($backend->get('key'));
	}

	public function testTheProcessedSchemaOfTheTableHasTheColumnsToo(): void
	{
		$fields = drupal_get_schema('cache_shape_example')['fields'];

		self::assertArrayHasKey('tags', $fields);
		self::assertArrayHasKey('checksum', $fields);
	}

	public function testADrupalSevenSerialKeyInstallsAndAutoIncrements(): void
	{
		$this->container->get('module_installer')->install(['serial_key_example']);

		$first = db_insert('serial_key_example')
			->fields(['name' => 'a'])
			->execute();
		$second = db_insert('serial_key_example')
			->fields(['name' => 'b'])
			->execute();

		self::assertGreaterThan($first, $second);
	}

	public function testTheDeclaredKeyOfASerialTableBecomesAUniqueKeyOnSqlite(): void
	{
		$schema = drupal_get_schema('serial_key_example');

		self::assertSame(['oid'], $schema['primary key']);
		self::assertSame(['oid', 'name'], $schema['unique keys']['legacy_primary']);
	}
}

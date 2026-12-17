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
		return ['cache_shape_example'];
	}

	protected function setUp(): void
	{
		parent::setUp();
		db_create_table(
			'cache_shape_example',
			drupal_get_schema_unprocessed('cache_shape_example', 'cache_shape_example'),
		);
	}

	public function testTheDatabaseBackendWritesAndReadsADrupalSevenCacheTable(): void
	{
		$backend = $this->container->get('cache.backend.database')->get('shape_example');

		$backend->set('key', 'value', time() + 3600, ['node:1']);

		self::assertSame('value', $backend->get('key')->data);
		self::assertTrue(db_field_exists('cache_shape_example', 'tags'));
		self::assertTrue(db_field_exists('cache_shape_example', 'checksum'));
	}

	public function testTheProcessedSchemaOfTheTableHasTheColumnsToo(): void
	{
		$fields = drupal_get_schema('cache_shape_example')['fields'];

		self::assertArrayHasKey('tags', $fields);
		self::assertArrayHasKey('checksum', $fields);
	}
}

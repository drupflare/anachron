<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

use Drupflare\Anachron\Drupal\Database\PersistedSchema;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class SchemaPersistenceTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['schema_counter_example'];
	}

	protected function setUp(): void
	{
		parent::setUp();
		$GLOBALS['schema_counter_example_calls'] = 0;
		drupal_static_reset('drupal_get_schema');
	}

	private function hookCalls(): int
	{
		return $GLOBALS['schema_counter_example_calls'];
	}

	private function clearCacheBin(): void
	{
		\Drupal::cache()->delete('drupal_get_schema');
		drupal_static_reset('drupal_get_schema');
	}

	private function installFile(): string
	{
		$module = \Drupal::moduleHandler()->getModule('schema_counter_example');
		return \Drupal::root() . '/' . $module->getPath() . '/schema_counter_example.install';
	}

	public function testTheFirstCallComputesAndPersistsTheSchema(): void
	{
		$schema = drupal_get_schema();

		self::assertSame(1, $this->hookCalls());
		self::assertSame('schema_counter_example', $schema['schema_counter_rows']['module']);
		self::assertSame('schema_counter_rows', $schema['schema_counter_rows']['name']);
		self::assertNotNull(\Drupal::keyValue('anachron.schema')->get('drupal_get_schema'));
	}

	public function testACacheClearReusesThePersistedSchema(): void
	{
		$first = drupal_get_schema();
		$calls = $this->hookCalls();

		$this->clearCacheBin();

		self::assertSame($first, drupal_get_schema());
		self::assertSame($calls, $this->hookCalls());
		self::assertNotFalse(\Drupal::cache()->get('drupal_get_schema'));
	}

	public function testAChangedInstallFileForcesARecompute(): void
	{
		drupal_get_schema();
		$calls = $this->hookCalls();
		$file = $this->installFile();
		$original = file_get_contents($file);

		try {
			file_put_contents($file, $original . "\n");
			clearstatcache();
			$this->clearCacheBin();

			drupal_get_schema();

			self::assertSame($calls + 1, $this->hookCalls());
		} finally {
			file_put_contents($file, $original);
			clearstatcache();
		}
	}

	public function testALargeSchemaIsStoredInRowsUnderTheRowLimitAndReadBack(): void
	{
		$schema = [];
		for ($i = 0; $i < 4000; $i++) {
			$schema["table_$i"] = ['description' => bin2hex(random_bytes(400)), 'module' => 'm'];
		}

		PersistedSchema::save('sig', $schema, 'big');

		$rows = \Drupal::keyValue('anachron.schema')->getAll();
		$chunks = array_filter(
			$rows,
			static fn($value, $name) => str_starts_with($name, 'big.'),
			ARRAY_FILTER_USE_BOTH,
		);
		self::assertGreaterThan(1, count($chunks));
		foreach ($chunks as $chunk) {
			self::assertLessThan(900000, strlen($chunk));
			self::assertNotFalse(
				json_encode($chunk),
				'the host request is JSON, so a row must be text',
			);
		}
		self::assertSame($schema, PersistedSchema::load('sig', 'big'));
		self::assertNull(PersistedSchema::load('other', 'big'));
	}

	public function testALostChunkIsAMissNotAnError(): void
	{
		PersistedSchema::save('sig', ['t' => ['module' => 'm']], 'lost');
		\Drupal::keyValue('anachron.schema')->delete('lost.0');

		self::assertNull(PersistedSchema::load('sig', 'lost'));
	}

	public function testAModuleEnabledAfterTheSchemaWasBuiltIsInTheNextRead(): void
	{
		self::assertFalse(drupal_get_schema('users_data'));

		$this->enableModules(['user']);

		self::assertIsArray(drupal_get_schema('users_data'));
	}

	public function testAnExplicitRebuildComputesAgain(): void
	{
		$first = drupal_get_schema();
		$calls = $this->hookCalls();

		self::assertSame($first, drupal_get_schema(null, true));
		self::assertSame($calls + 1, $this->hookCalls());
	}
}

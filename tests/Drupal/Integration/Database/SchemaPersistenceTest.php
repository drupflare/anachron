<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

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
		$mtime = filemtime($file);

		try {
			touch($file, $mtime + 100);
			clearstatcache();
			$this->clearCacheBin();

			drupal_get_schema();

			self::assertSame($calls + 1, $this->hookCalls());
		} finally {
			touch($file, $mtime);
			clearstatcache();
		}
	}

	public function testAnExplicitRebuildComputesAgain(): void
	{
		$first = drupal_get_schema();
		$calls = $this->hookCalls();

		self::assertSame($first, drupal_get_schema(null, true));
		self::assertSame($calls + 1, $this->hookCalls());
	}
}

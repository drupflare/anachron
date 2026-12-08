<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class SystemTableTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node'];

	protected function setUp(): void
	{
		parent::setUp();
		CompatibilityRecord::reset();
	}

	private function weight(string $module): int
	{
		return (int) $this->config('core.extension')->get("module.$module");
	}

	public function testTheTableListsTheInstalledModulesWithTheirConfigWeights(): void
	{
		$rows = db_select('system', 's')
			->fields('s', ['name', 'status', 'weight'])
			->condition('type', 'module')
			->condition('name', ['node', 'user', 'comment'], 'IN')
			->orderBy('name')
			->execute()
			->fetchAllAssoc('name');

		self::assertSame(1, (int) $rows['node']->status);
		self::assertSame($this->weight('node'), (int) $rows['node']->weight);
		self::assertSame(1, (int) $rows['user']->status);
		self::assertSame(0, (int) $rows['comment']->status);
	}

	public function testALegacyReadOfTheInstalledModulesAnswers(): void
	{
		$names = db_query('SELECT name FROM {system} WHERE type = :type AND status = :status', [
			':type' => 'module',
			':status' => 1,
		])->fetchCol();

		self::assertContains('node', $names);
		self::assertNotContains('comment', $names);
	}

	public function testAWeightWrittenWithTheQueryBuilderReachesTheConfig(): void
	{
		db_update('system')
			->fields(['weight' => 20])
			->condition('name', 'node')
			->condition('type', 'module')
			->execute();

		self::assertSame(20, $this->weight('node'));
		self::assertSame(
			[['shim' => 'system table', 'outcome' => 'changed', 'detail' => 'node weight 20']],
			CompatibilityRecord::all(),
		);
	}

	public function testAWeightWrittenWithRawSqlReachesTheConfig(): void
	{
		db_query("UPDATE {system} SET weight = 11 WHERE name = 'user'");

		self::assertSame(11, $this->weight('user'));
	}

	public function testAnInsertAndADeleteAreKeptInStateAndReadBack(): void
	{
		db_delete('system')->condition('name', 'user')->condition('type', 'module')->execute();
		db_insert('system')
			->fields(['name' => 'ghost', 'type' => 'module', 'status' => 1, 'filename' => 'x'])
			->execute();

		$names = db_select('system', 's')
			->fields('s', ['name'])
			->execute()
			->fetchCol();
		self::assertContains('ghost', $names);
		self::assertNotContains('user', $names);
	}

	public function testAStatusWriteInstallsTheModuleAtOnce(): void
	{
		db_update('system')
			->fields(['status' => 1])
			->condition('name', 'comment')
			->condition('type', 'module')
			->execute();

		self::assertArrayHasKey('comment', $this->config('core.extension')->get('module'));
	}

	public function testASchemaWriteGoesToTheKeyValueStore(): void
	{
		db_update('system')
			->fields(['schema_version' => 7123])
			->condition('name', 'node')
			->condition('type', 'module')
			->execute();

		self::assertSame(7123, (int) \Drupal::keyValue('system.schema')->get('node'));
	}

	public function testRebuildModuleDataListsModulesWithStatusAndDependencies(): void
	{
		$modules = system_rebuild_module_data();

		self::assertSame(1, $modules['node']->status);
		self::assertSame(0, $modules['comment']->status);
		self::assertSame('module', $modules['node']->type);
		self::assertIsString($modules['node']->info['name']);
		self::assertSame('core/modules/node/node.module', $modules['node']->uri);
		self::assertContains('text', array_keys($modules['node']->requires));
		self::assertArrayHasKey('node', $modules['text']->required_by);
		foreach ($modules['node']->info['dependencies'] as $dependency) {
			self::assertStringNotContainsString(':', $dependency);
		}
	}

	public function testAnOtherTableIsNotGivenASystemTable(): void
	{
		db_query('SELECT 1')->fetchField();

		self::assertFalse(\Drupal::database()->schema()->tableExists('system'));
	}
}

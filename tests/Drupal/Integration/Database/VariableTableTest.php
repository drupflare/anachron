<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

use Drupflare\Anachron\Drupal\Database\VariableTable;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class VariableTableTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system'];

	private function stored(string $name): mixed
	{
		$value = db_query('SELECT value FROM {variable} WHERE name = :n', [
			':n' => $name,
		])->fetchField();
		return $value === false ? null : unserialize($value, ['allowed_classes' => false]);
	}

	public function testAVariableSetThroughTheLegacyApiIsReadFromTheTable(): void
	{
		variable_set('anachron_test_list', ['a' => 1]);

		self::assertSame(['a' => 1], $this->stored('anachron_test_list'));
	}

	public function testALikeQueryFindsVariablesByPrefix(): void
	{
		variable_set('anachron_test_one', 1);
		variable_set('anachron_test_two', 2);
		variable_set('other_name', 3);

		$names = db_query('SELECT name FROM {variable} WHERE name LIKE :p ORDER BY name', [
			':p' => 'anachron_test_%',
		])->fetchCol();

		self::assertSame(['anachron_test_one', 'anachron_test_two'], $names);
	}

	public function testAVariableDeletedWithVariableDelIsGoneAtTheNextRead(): void
	{
		variable_set('anachron_test_gone', 'bye');
		self::assertSame('bye', $this->stored('anachron_test_gone'));

		variable_del('anachron_test_gone');

		self::assertNull($this->stored('anachron_test_gone'));
	}

	public function testSiteNameComesFromTheSiteConfig(): void
	{
		$this->config('system.site')->set('name', 'Test Site')->save();

		self::assertSame('Test Site', $this->stored('site_name'));
	}

	public function testFlushAppliesAnInsertedRowAndADeletedRow(): void
	{
		variable_set('anachron_test_remove', 'old');
		VariableTable::sync(\Drupal::database());

		\Drupal::database()
			->insert('variable')
			->fields(['name' => 'anachron_test_add', 'value' => serialize('new')])
			->execute();
		\Drupal::database()
			->delete('variable')
			->condition('name', 'anachron_test_remove')
			->execute();
		VariableTable::flush(\Drupal::database());

		self::assertSame('new', variable_get('anachron_test_add'));
		self::assertNull(variable_get('anachron_test_remove'));
	}

	public function testALegacyBuilderWriteReachesState(): void
	{
		variable_set('anachron_test_old', 'x');
		variable_set('anachron_test_uninstall_a', 1);
		variable_set('anachron_test_uninstall_b', 2);

		db_merge('variable')
			->key(['name' => 'anachron_test_merged'])
			->fields(['value' => serialize('m')])
			->execute();
		db_delete('variable')->condition('name', 'anachron_test_uninstall_%', 'LIKE')->execute();

		self::assertSame('m', variable_get('anachron_test_merged'));
		self::assertNull(variable_get('anachron_test_uninstall_a'));
		self::assertNull(variable_get('anachron_test_uninstall_b'));
		self::assertSame('x', variable_get('anachron_test_old'));
	}

	public function testALegacyRawWriteReachesState(): void
	{
		variable_set('anachron_test_raw_a', 1);
		variable_set('anachron_test_raw_keep', 2);

		db_query('DELETE FROM {variable} WHERE name = :n', [':n' => 'anachron_test_raw_a']);

		self::assertNull(variable_get('anachron_test_raw_a'));
		self::assertSame(2, variable_get('anachron_test_raw_keep'));
	}
}

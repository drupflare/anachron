<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupflare\Anachron\Drupal\Database\MirroredTables;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class MirroredTablesTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system', 'user', 'field', 'entity_test'];

	protected function setUp(): void
	{
		parent::setUp();
		MirroredTables::forget();
		$this->addField('field_note', 'Note', true);
	}

	private function addField(string $name, string $label, bool $required): void
	{
		FieldStorageConfig::create([
			'field_name' => $name,
			'entity_type' => 'entity_test',
			'type' => 'string',
			'cardinality' => 1,
		])->save();
		FieldConfig::create([
			'field_name' => $name,
			'entity_type' => 'entity_test',
			'bundle' => 'entity_test',
			'label' => $label,
			'required' => $required,
		])->save();
	}

	public function testAJoinedBuilderFindsTheEntityTypesOfAFieldType(): void
	{
		$query = db_select('field_config_instance', 'fci');
		$query->join('field_config', 'fc', 'fc.id = fci.field_id');
		$query->distinct();
		$query->fields('fci', ['entity_type']);
		$query->condition('fc.type', 'string');
		$query->condition('fc.deleted', 0);

		self::assertSame(['entity_test'], $query->execute()->fetchCol());
	}

	public function testARawQueryReadsTheInstanceWithItsSerializedData(): void
	{
		$row = db_query(
			'SELECT id, field_id, bundle, deleted, data FROM {field_config_instance} WHERE field_name = :name',
			[':name' => 'field_note'],
		)->fetchObject();
		$data = unserialize($row->data, ['allowed_classes' => false]);

		self::assertSame('entity_test', $row->bundle);
		self::assertSame(0, (int) $row->deleted);
		self::assertSame('Note', $data['label']);
		self::assertTrue($data['required']);
		$field = db_query(
			'SELECT type, cardinality, storage_type FROM {field_config} WHERE id = :id',
			[
				':id' => $row->field_id,
			],
		)->fetchObject();
		self::assertSame('string', $field->type);
		self::assertSame(1, (int) $field->cardinality);
		self::assertSame('field_sql_storage', $field->storage_type);
	}

	public function testAChangeToTheFieldConfigReachesTheTables(): void
	{
		self::assertSame(1, $this->instanceCount());

		$this->addField('field_extra', 'Extra', false);
		self::assertSame(2, $this->instanceCount());

		FieldConfig::loadByName('entity_test', 'entity_test', 'field_note')->delete();
		self::assertSame(1, $this->instanceCount());
		self::assertSame(
			'Extra',
			unserialize(db_query('SELECT data FROM {field_config_instance}')->fetchField(), [
				'allowed_classes' => false,
			])['label'],
		);
	}

	public function testTheRegistryAnswersEmptyAndTakesWrites(): void
	{
		$read = static fn() => db_query(
			'SELECT DISTINCT name, filename FROM {registry} WHERE (type=:type AND ( filename like :filename OR name like :name ))',
			[':type' => 'class', ':filename' => '%Foo%', ':name' => '%Foo%'],
		)->fetchAll();
		self::assertSame([], $read());

		db_insert('registry')
			->fields([
				'name' => 'FooBar',
				'type' => 'class',
				'filename' => 'sites/all/modules/foo/FooBar.inc',
				'module' => 'foo',
				'weight' => 0,
			])
			->execute();

		self::assertCount(1, $read());
		self::assertSame(
			0,
			(int) db_select('registry_file')->countQuery()->execute()->fetchField(),
		);
	}

	private function instanceCount(): int
	{
		return (int) db_query('SELECT COUNT(*) FROM {field_config_instance}')->fetchField();
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Migrate;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\user\Entity\User;
use Drupflare\Anachron\Drupal\Entity\DeclaredFields;
use Drupflare\Anachron\Drupal\Migrate\DrupalSevenContribData;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class DrupalSevenContribDataTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'field', 'text', 'filter'];

	private string $file = '';

	protected static function getTestModules(): array
	{
		return ['migrate_contrib_example'];
	}

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installSchema('migrate_contrib_example', [
			'migrate_contrib_rows',
			'migrate_contrib_extra',
		]);
	}

	protected function tearDown(): void
	{
		Database::removeConnection('anachron_d7');
		is_file($this->file) && unlink($this->file);
		parent::tearDown();
	}

	public function testContribRowsVariablesAndFieldValuesArriveOnce(): void
	{
		$source = $this->drupalSevenDatabase();
		$carry = new DrupalSevenContribData($source, Database::getConnection());

		$report = $carry->carry();

		self::assertSame(2, $report['tables']['migrate_contrib_rows']);
		self::assertSame(
			'not in the Drupal 7 database',
			$report['skipped']['migrate_contrib_extra'],
		);
		self::assertSame(['EUR'], variable_get('contrib_currencies'));
		self::assertSame(1, $report['fields']['contrib_row.box.field_tag']);
		$object = (object) ['pid' => 1, 'kind' => 'box'];
		DeclaredFields::load('contrib_row', [1 => $object]);
		self::assertSame(['red', 'blue'], array_column($object->field_tag[LANGUAGE_NONE], 'value'));
		self::assertSame(1, $report['fields']['contrib_row.box.field_note']);
		self::assertSame('n', $object->field_note[LANGUAGE_NONE][0]['value']);

		$again = (new DrupalSevenContribData($source, Database::getConnection()))->carry();

		self::assertSame(0, $again['tables']['migrate_contrib_rows']);
		self::assertSame(0, $again['fields']['contrib_row.box.field_tag']);
		self::assertSame([], $again['variables']);
	}

	/**
	 * The first field loads the user; the second is made afterwards and must still be written.
	 */
	public function testAFieldMadeAfterItsEntityWasLoadedIsStillWritten(): void
	{
		$this->installSchema('user', ['users_data']);
		User::create(['uid' => 5, 'name' => 'five'])->save();
		$source = $this->drupalSevenDatabase();
		foreach (['field_first' => 21, 'field_second' => 22] as $name => $id) {
			$source
				->insert('field_config')
				->fields([
					'id' => $id,
					'type' => 'text',
					'data' => 'a:0:{}',
					'cardinality' => 1,
					'deleted' => 0,
				])
				->execute();
			$source
				->insert('field_config_instance')
				->fields([
					'field_id' => $id,
					'field_name' => $name,
					'entity_type' => 'user',
					'bundle' => 'user',
					'data' => 'a:0:{}',
					'deleted' => 0,
				])
				->execute();
			$source->query(
				"CREATE TABLE {field_data_$name} (entity_type TEXT, bundle TEXT, deleted INTEGER," .
					" entity_id INTEGER, language TEXT, delta INTEGER, {$name}_value TEXT)",
			);
			$source
				->insert("field_data_$name")
				->fields([
					'entity_type' => 'user',
					'bundle' => 'user',
					'deleted' => 0,
					'entity_id' => 5,
					'language' => 'und',
					'delta' => 0,
					"{$name}_value" => $name,
				])
				->execute();
		}

		(new DrupalSevenContribData($source, Database::getConnection()))->carry();

		$user = \Drupal::entityTypeManager()->getStorage('user')->loadUnchanged(5);
		self::assertSame('field_first', $user->get('field_first')->value);
		self::assertSame('field_second', $user->get('field_second')->value);
	}

	private function drupalSevenDatabase(): Connection
	{
		$this->file = (string) tempnam(sys_get_temp_dir(), 'anachron_d7_');
		$info = Database::getConnectionInfo('default')['default'];
		$info['database'] = $this->file;
		$info['prefix'] = '';
		Database::addConnectionInfo('anachron_d7', 'default', $info);
		$db = Database::getConnection('default', 'anachron_d7');
		foreach (
			[
				'CREATE TABLE {migrate_contrib_rows} (pid INTEGER PRIMARY KEY, kind TEXT)',
				"INSERT INTO {migrate_contrib_rows} VALUES (1, 'box'), (2, 'box')",
				'CREATE TABLE {variable} (name TEXT PRIMARY KEY, value BLOB)',
				'CREATE TABLE {field_config} (id INTEGER, type TEXT, data BLOB, cardinality INTEGER,' .
				' deleted INTEGER)',
				'CREATE TABLE {field_config_instance} (field_id INTEGER, field_name TEXT,' .
				' entity_type TEXT, bundle TEXT, data BLOB, deleted INTEGER)',
				'CREATE TABLE {field_data_field_tag} (entity_type TEXT, bundle TEXT, deleted INTEGER,' .
				' entity_id INTEGER, language TEXT, delta INTEGER, field_tag_value TEXT)',
				"INSERT INTO {field_data_field_tag} VALUES ('contrib_row', 'box', 0, 1, 'und', 0, 'red')," .
				" ('contrib_row', 'box', 0, 1, 'und', 1, 'blue')",
			]
			as $statement
		) {
			$db->query($statement, [], ['allow_square_brackets' => true]);
		}
		$db->insert('field_config')
			->fields([
				'id' => 7,
				'type' => 'text',
				'data' => 'a:0:{}',
				'cardinality' => -1,
				'deleted' => 0,
			])
			->execute();
		$db->insert('field_config_instance')
			->fields([
				'field_id' => 7,
				'field_name' => 'field_tag',
				'entity_type' => 'contrib_row',
				'bundle' => 'box',
				'data' => serialize(['label' => 'Tag']),
				'deleted' => 0,
			])
			->execute();
		// a second field on the same entity, which writing the first must not write again
		$db->insert('field_config')
			->fields([
				'id' => 8,
				'type' => 'text',
				'data' => 'a:0:{}',
				'cardinality' => 1,
				'deleted' => 0,
			])
			->execute();
		$db->insert('field_config_instance')
			->fields([
				'field_id' => 8,
				'field_name' => 'field_note',
				'entity_type' => 'contrib_row',
				'bundle' => 'box',
				'data' => serialize(['label' => 'Note']),
				'deleted' => 0,
			])
			->execute();
		foreach (
			[
				'CREATE TABLE {field_data_field_note} (entity_type TEXT, bundle TEXT, deleted INTEGER,' .
				' entity_id INTEGER, language TEXT, delta INTEGER, field_note_value TEXT)',
				"INSERT INTO {field_data_field_note} VALUES ('contrib_row', 'box', 0, 1, 'und', 0, 'n')",
			]
			as $statement
		) {
			$db->query($statement, [], ['allow_square_brackets' => true]);
		}
		$db->insert('variable')
			->fields(['name' => 'contrib_currencies', 'value' => serialize(['EUR'])])
			->execute();
		return $db;
	}
}

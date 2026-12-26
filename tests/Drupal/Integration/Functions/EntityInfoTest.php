<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Field;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use Drupflare\Anachron\Drupal\Field\LegacyFieldIds;
use Drupflare\Anachron\Drupal\Field\LegacyFieldInstance;
use Drupflare\Anachron\Drupal\Form\ArrayAccessFormState;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class EntityInfoTest extends IntegrationTestCase
{
	protected static $modules = [
		'system',
		'user',
		'field',
		'text',
		'filter',
		'node',
		'datetime',
		'taxonomy',
	];

	protected static function getTestModules(): array
	{
		return ['entity_load_example', 'field_array_example', 'entity_declared_example'];
	}

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installEntitySchema('node');
		$this->installEntitySchema('taxonomy_term');
		$this->installConfig(['node', 'taxonomy']);
		NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
	}

	public function testEntityExtractIdsReadsTheKeysOfALegacyEntityObject(): void
	{
		$entity = (object) ['id' => 7, 'name' => 'Seven'];

		self::assertSame(
			[7, null, 'entity_declared'],
			entity_extract_ids('entity_declared', $entity),
		);
		self::assertNull(entity_language('entity_declared', $entity));
		self::assertNull(entity_language('entity_declared', null));
		self::assertSame(
			[null, null, 'entity_declared'],
			entity_extract_ids('entity_declared', null),
		);
	}

	public function testANodeTypeGetsTheDrupalSevenShape(): void
	{
		$info = entity_get_info('node');

		self::assertSame('Content', $info['label']);
		self::assertSame('node', $info['base table']);
		self::assertSame('node_revision', $info['revision table']);
		self::assertTrue($info['fieldable']);
		self::assertSame('nid', $info['entity keys']['id']);
		self::assertSame('vid', $info['entity keys']['revision']);
		self::assertSame('type', $info['entity keys']['bundle']);
		self::assertSame('title', $info['entity keys']['label']);
		self::assertSame('langcode', $info['entity keys']['language']);
		self::assertSame(['label' => 'Page'], $info['bundles']['page']);
		self::assertArrayHasKey('full', $info['view modes']);
	}

	public function testAKeyWithNoCounterpartIsLeftOutRatherThanInvented(): void
	{
		$info = entity_get_info('node');

		foreach (['load hook', 'uri callback', 'access callback'] as $key) {
			self::assertArrayNotHasKey($key, $info);
		}
		$user = entity_get_info('user');
		self::assertArrayNotHasKey('revision table', $user);
		self::assertSame('', $user['entity keys']['revision']);
	}

	public function testTheControllerClassCanBeInspectedButRefusesEveryCall(): void
	{
		$class = entity_get_info('node')['controller class'];

		self::assertSame('DrupalDefaultEntityController', $class);
		self::assertSame(
			['DrupalEntityControllerInterface' => 'DrupalEntityControllerInterface'],
			class_implements($class),
		);
		$this->expectException(\LogicException::class);
		(new $class('node'))->load([1]);
	}

	public function testANullIdLoadsNothingAndAnEmptyListLoadsEveryEntity(): void
	{
		$user = User::create(['name' => 'ada']);
		$user->save();

		self::assertSame([], entity_load('user', [null]));
		self::assertFalse(user_load(null));
		self::assertCount(1, entity_load('user', [$user->id()]));
		self::assertNotEmpty(entity_load('user', false));
	}

	public function testAnUnknownTypeAnswersAnEmptyArrayAndNoArgumentListsEveryType(): void
	{
		self::assertSame([], entity_get_info('no_such_entity_type'));
		$all = entity_get_info();
		self::assertArrayHasKey('node', $all);
		self::assertArrayHasKey('user', $all);
		self::assertSame($all['node'], entity_get_info('node'));
	}

	public function testAnEntityLoadHookThatReadsFieldInstancesDoesNotRecurse(): void
	{
		FieldStorageConfig::create([
			'field_name' => 'field_note',
			'entity_type' => 'node',
			'type' => 'string',
		])->save();
		FieldConfig::create([
			'field_name' => 'field_note',
			'entity_type' => 'node',
			'bundle' => 'page',
		])->save();
		\Drupal::entityTypeManager()->getStorage('field_config')->resetCache();

		self::assertArrayHasKey('field_note', field_info_instances('node', 'page'));
		self::assertGreaterThan(0, \Drupal::state()->get('entity_load_example'));
		self::assertLessThan(10, \Drupal::state()->get('entity_load_example'));
	}

	public function testALoaderHelperNamedLikeAConfigEntityLoadHookIsNotCalled(): void
	{
		CompatibilityRecord::reset();
		FilterFormat::create(['format' => 'plain', 'name' => 'Plain'])->save();
		\Drupal::entityTypeManager()->getStorage('filter_format')->resetCache();

		self::assertSame('Plain', FilterFormat::load('plain')->label());
		$notes = array_column(CompatibilityRecord::all(), 'detail', 'shim');
		self::assertStringContainsString(
			'entity_load_example_filter_format_load',
			$notes['entity load hook'],
		);
	}

	public function testLoadingATypeNoModuleRegistersAnswersNothingAndIsRecorded(): void
	{
		CompatibilityRecord::reset();

		self::assertSame([], entity_load('search_api_index', false));
		self::assertNull(entity_load('search_api_index', 'main'));
		self::assertStringContainsString(
			'search_api_index',
			array_column(CompatibilityRecord::all(), 'detail', 'shim')['entity_load()'],
		);
	}

	public function testALoadHookForATypeDrupalSevenHadStillRuns(): void
	{
		$node = Node::create(['type' => 'page', 'title' => 'First']);
		$node->save();
		\Drupal::entityTypeManager()->getStorage('node')->resetCache();
		Node::load($node->id());

		self::assertSame([(int) $node->id()], \Drupal::state()->get('entity_load_example_node'));
	}

	public function testFieldInfoFieldsListsEachFieldAsAnArrayWithItsBundles(): void
	{
		FieldStorageConfig::create([
			'field_name' => 'field_note',
			'entity_type' => 'node',
			'type' => 'string',
		])->save();
		FieldConfig::create([
			'field_name' => 'field_note',
			'entity_type' => 'node',
			'bundle' => 'page',
		])->save();

		$fields = field_info_fields();
		self::assertSame('field_note', $fields['field_note']['field_name']);
		self::assertSame('string', $fields['field_note']['type']);
		self::assertSame('core', $fields['field_note']['module']);
		self::assertSame(['node' => ['page']], $fields['field_note']['bundles']);
		self::assertSame(1, $fields['field_note']['cardinality']);
		self::assertArrayHasKey('value', $fields['field_note']['columns']);
	}

	public function testAnInstanceReadsAsADrupalSevenArrayAndNamesTheKeysItLacks(): void
	{
		$this->addNoteField();
		LegacyFieldInstance::resetGaps();

		$summary = field_array_example_summary('node', 'page');

		self::assertSame(
			[
				'page',
				'string_textfield',
				FieldConfig::loadByName('node', 'page', 'field_note')->getSettings(),
				true,
				'fallback',
			],
			$summary['field_note'],
		);
		self::assertSame(
			['node.page.no_such_key by field_array_example' => 1],
			anachron_field_instance_gaps()['unmapped'],
		);
	}

	public function testAnInstanceMapsEveryKeyAModuleReads(): void
	{
		$this->addNoteField();
		$instance = field_info_instance('node', 'field_note', 'page');

		self::assertSame(LegacyFieldIds::instanceId('node.page.field_note'), $instance['id']);
		self::assertSame(LegacyFieldIds::storageId('field_note'), $instance['field_id']);
		self::assertSame('field_note', $instance['field_name']);
		self::assertSame('node', $instance['entity_type']);
		self::assertSame('page', $instance['bundle']);
		self::assertSame('Note', $instance['label']);
		self::assertSame('A note', $instance['description']);
		self::assertTrue($instance['required']);
		self::assertFalse($instance['deleted']);
		self::assertSame(7, $instance['widget']['weight']);
		self::assertSame('core', $instance['widget']['module']);
		self::assertSame('string', $instance['display']['default']['type']);
		self::assertSame('inline', $instance['display']['default']['label']);
		self::assertSame('core', $instance['display']['default']['module']);
		self::assertNull($instance['default_value']);
		self::assertSame(LegacyFieldInstance::KEYS, array_keys(iterator_to_array($instance)));
		self::assertCount(count(LegacyFieldInstance::KEYS), $instance);
		self::assertFalse(isset($instance['field_note_missing']));
		self::assertInstanceOf(FieldConfig::class, $instance->entity());
	}

	public function testAWriteToAnInstanceIsKeptOnTheCopyUntilTheFieldIsUpdated(): void
	{
		$this->addNoteField();
		$instance = field_info_instance('node', 'field_note', 'page');

		$instance['label'] = 'Renamed';

		self::assertSame('Renamed', $instance['label']);
		self::assertSame('Renamed', $instance->toArray()['label']);
		self::assertSame('Note', FieldConfig::loadByName('node', 'page', 'field_note')->label());
	}

	public function testFieldInfoFieldAnswersAnArrayOrNull(): void
	{
		$this->addNoteField();

		$field = field_info_field('field_note');
		self::assertSame('field_note', $field['field_name']);
		self::assertSame('node.field_note', $field['id']);
		self::assertFalse($field['deleted']);
		self::assertSame(['node' => ['page']], $field['bundles']);
		self::assertNull(field_info_field('no_such_field'));
	}

	public function testTheDrupalEightAlphaFieldInfoServiceFindsAFieldByItsIntegerId(): void
	{
		$this->addNoteField();

		$info = Field::fieldInfo();
		$field = $info->getFieldById(LegacyFieldIds::storageId('field_note'));
		self::assertSame('field_note', $field->field_name);
		self::assertSame('core', $field->module);
		self::assertSame('field_note', $info->getField('field_note')->field_name);
		self::assertNull($info->getFieldById(9999));
		self::assertNull($info->getField('no_such_field'));
	}

	public function testTheTypeListsHaveTheDrupalSevenShape(): void
	{
		$types = field_info_field_types();
		self::assertSame('Short text', $types['string']['label']);
		self::assertSame('core', $types['string']['module']);
		self::assertSame('string_textfield', $types['string']['default_widget']);
		self::assertArrayHasKey('max_length', $types['string']['settings']);
		self::assertSame($types['string'], field_info_field_types('string'));
		self::assertSame([], field_info_field_types('no_such_type'));

		$widget = field_info_widget_types('string_textfield');
		self::assertContains('string', $widget['field types']);
		self::assertSame(60, $widget['settings']['size']);
		self::assertSame('core', $widget['module']);

		$formatter = field_info_formatter_types('string');
		self::assertContains('string', $formatter['field types']);
		self::assertArrayHasKey('link_to_entity', $formatter['settings']);
		self::assertArrayHasKey('string', field_info_formatter_types());
	}

	public function testFieldInfoCollateFieldsGroupsFieldsIdsAndInstances(): void
	{
		$this->addNoteField();

		$info = _field_info_collate_fields();
		$id = $info['field_ids']['field_note'];

		self::assertSame('field_note', $info['fields'][$id]['field_name']);
		self::assertSame($id, $info['fields'][$id]['id']);
		self::assertArrayHasKey('field_note', $info['instances']['node']['page']);
		self::assertArrayHasKey('form', $info['extra_fields']['node']['page']);
		self::assertNull(_field_info_collate_fields(true));
	}

	private function addNoteField(): void
	{
		FieldStorageConfig::create([
			'field_name' => 'field_note',
			'entity_type' => 'node',
			'type' => 'string',
		])->save();
		FieldConfig::create([
			'field_name' => 'field_note',
			'entity_type' => 'node',
			'bundle' => 'page',
			'label' => 'Note',
			'description' => 'A note',
			'required' => true,
		])->save();
		$repository = \Drupal::service('entity_display.repository');
		$repository
			->getFormDisplay('node', 'page')
			->setComponent('field_note', ['type' => 'string_textfield', 'weight' => 7])
			->save();
		$repository
			->getViewDisplay('node', 'page')
			->setComponent('field_note', ['type' => 'string', 'label' => 'inline'])
			->save();
	}

	public function testFieldInstancesAreGroupedByEntityTypeBundleAndName(): void
	{
		FieldStorageConfig::create([
			'field_name' => 'field_note',
			'entity_type' => 'node',
			'type' => 'string',
		])->save();
		FieldConfig::create([
			'field_name' => 'field_note',
			'entity_type' => 'node',
			'bundle' => 'page',
		])->save();

		self::assertArrayHasKey('field_note', field_info_instances('node', 'page'));
		self::assertArrayHasKey('page', field_info_instances('node'));
		self::assertArrayHasKey('field_note', field_info_instances()['node']['page']);
		self::assertSame([], field_info_instances('node', 'article'));
		self::assertSame([], field_info_instances('user'));
	}

	public function testADrupalSevenFormatterNameBecomesTheCorePlugin(): void
	{
		$known = anachron_field_component('formatter', 'taxonomy_term_reference_link', [
			'weight' => 1,
		]);
		$unknown = anachron_field_component('formatter', 'no_such_formatter', ['weight' => 1]);

		self::assertSame(['type' => 'entity_reference_label', 'weight' => 1], $known);
		self::assertSame(['weight' => 1], $unknown);
	}

	public function testDrupalSevenCodeGetsItsInstancesAsPlainArrays(): void
	{
		field_create_field(['field_name' => 'field_plain', 'type' => 'string', 'cardinality' => 1]);
		field_create_instance([
			'field_name' => 'field_plain',
			'entity_type' => 'node',
			'bundle' => 'page',
			'label' => 'Plain',
		]);

		$instance = legacy_field_info_instances('node', 'page')['field_plain'];
		self::assertSame(
			'Plain',
			legacy_field_info_instance('node', 'field_plain', 'page')['label'],
		);

		self::assertIsArray($instance);
		self::assertSame('Plain', ['extra' => 1] + $instance === [] ? '' : $instance['label']);
	}

	public function testAFieldMadeWithoutAnEntityTypeTakesAnInstanceOnAnyEntityType(): void
	{
		field_create_field([
			'field_name' => 'field_shared',
			'type' => 'string',
			'cardinality' => 1,
		]);
		field_create_instance([
			'field_name' => 'field_shared',
			'entity_type' => 'node',
			'bundle' => 'page',
			'label' => 'Shared',
		]);
		$instance = field_create_instance([
			'field_name' => 'field_shared',
			'entity_type' => 'user',
			'bundle' => 'user',
			'label' => 'Shared',
		]);

		self::assertSame('user', $instance->getTargetEntityTypeId());
		$storage = FieldStorageConfig::loadByName('user', 'field_shared');
		self::assertNotNull($storage);
		self::assertSame('string', $storage->getType());
		self::assertArrayHasKey('field_shared', field_info_instances('user', 'user'));
	}

	public function testADrupalSevenFieldArrayNamesItsOwnType(): void
	{
		$storage = $this->createStub(\Drupal\field\FieldStorageConfigInterface::class);
		$storage->method('getType')->willReturn('retrofit_field:line_item_reference');
		$storage->method('getColumns')->willReturn([]);

		self::assertSame('line_item_reference', anachron_legacy_field($storage)['type']);
	}

	public function testASettingTheCoreTypeDoesNotKnowIsKeptForDrupalSevenCode(): void
	{
		field_create_field([
			'field_name' => 'field_marked',
			'type' => 'string',
			'settings' => ['anachron_marker' => true],
		]);

		self::assertTrue(field_info_field('field_marked')['settings']['anachron_marker']);
	}

	public function testDrupalSevenIndexColumnsAreNotAddedToACoreType(): void
	{
		$storage = field_create_field([
			'field_name' => 'field_counted',
			'type' => 'number_integer',
			'indexes' => ['fid' => ['fid']],
		]);

		self::assertSame([], $storage->getIndexes());
	}

	public function testDrupalSevenFieldTypeNamesBecomeTheCoreTypes(): void
	{
		$number = field_create_field(['field_name' => 'field_count', 'type' => 'number_integer']);
		$date = field_create_field(['field_name' => 'field_when', 'type' => 'date']);

		self::assertSame('integer', $number->getType());
		field_update_field(['field_name' => 'field_count', 'type' => 'number_integer']);
		self::assertSame('datetime', $date->getType());
	}

	public function testAnInstanceOnATermTakesTheStorageAFieldMadeForNodes(): void
	{
		field_create_field([
			'field_name' => 'field_pano_image',
			'type' => 'string',
			'cardinality' => 1,
		]);
		field_create_instance([
			'field_name' => 'field_pano_image',
			'entity_type' => 'node',
			'bundle' => 'page',
			'label' => 'Image',
		]);
		Vocabulary::create(['vid' => 'panopoly_categories', 'name' => 'Categories'])->save();

		$instance = field_create_instance([
			'field_name' => 'field_pano_image',
			'entity_type' => 'taxonomy_term',
			'bundle' => 'panopoly_categories',
			'label' => 'Image',
		]);

		self::assertSame('taxonomy_term', $instance->getTargetEntityTypeId());
		self::assertArrayHasKey(
			'field_pano_image',
			field_info_instances('taxonomy_term', 'panopoly_categories'),
		);
	}

	public function testAnInstanceForABundleThatDoesNotExistIsNotSavedAndDoesNotThrow(): void
	{
		field_create_field(['field_name' => 'field_early', 'type' => 'string', 'cardinality' => 1]);

		field_create_instance([
			'field_name' => 'field_early',
			'entity_type' => 'node',
			'bundle' => 'not_made_yet',
			'label' => 'Early',
		]);

		self::assertArrayNotHasKey('field_early', field_info_instances('node', 'not_made_yet'));

		NodeType::create(['type' => 'not_made_yet', 'name' => 'Later'])->save();

		self::assertArrayHasKey('field_early', field_info_instances('node', 'not_made_yet'));
	}

	public function testATypeDeclaredWithHookEntityInfoIsDescribedAndListed(): void
	{
		$info = entity_get_info('entity_declared');

		self::assertSame('Declared', $info['label']);
		self::assertSame('entity_declared_rows', $info['base table']);
		self::assertSame('DrupalDefaultEntityController', $info['controller class']);
		self::assertSame('entity_declared_load', $info['load hook']);
		self::assertSame(['id', 'name'], $info['schema_fields_sql']['base table']);
		self::assertArrayHasKey('entity_declared', entity_get_info());
	}

	public function testADeclaredTypesUriAndLabelCallbacksAnswerAsDrupalSevenDid(): void
	{
		$entity = (object) ['id' => 4, 'name' => 'four'];

		self::assertSame(
			[
				'path' => 'declared/4',
				'options' => ['entity_type' => 'entity_declared', 'entity' => $entity],
			],
			entity_uri('entity_declared', $entity),
		);
		self::assertSame('Labelled four', entity_label('entity_declared', $entity));
	}

	public function testAnEntityInfoAlterReachesADeclaredType(): void
	{
		self::assertTrue(entity_get_info('entity_declared')['altered']);
		self::assertTrue(entity_get_info()['entity_declared']['altered']);
	}

	public function testAFieldCallOnADeclaredTypeIsRecordedAsNotStored(): void
	{
		CompatibilityRecord::reset();

		field_attach_insert('entity_declared', (object) ['id' => 4]);

		self::assertStringContainsString(
			'entity_declared',
			array_column(CompatibilityRecord::all(), 'detail', 'shim')['field_attach_insert()'],
		);
	}

	public function testAFieldableDeclaredTypeIsADrupalElevenTypeOverItsBaseTable(): void
	{
		$definition = \Drupal::entityTypeManager()->getDefinition('entity_pane');

		self::assertSame('entity_pane_rows', $definition->getBaseTable());
		self::assertSame(['text', 'image'], array_keys(field_info_bundles('entity_pane')));
		self::assertSame('Pane', entity_get_info('entity_pane')['label']);
		self::assertSame(
			'DrupalDefaultEntityController',
			entity_get_info('entity_pane')['controller class'],
		);
		self::assertFalse(\Drupal::entityTypeManager()->hasDefinition('entity_declared'));

		// installing and uninstalling leave the base table to the module's own schema
		$schema = \Drupal::database()->schema();
		$updates = \Drupal::entityDefinitionUpdateManager();
		$updates->installFieldableEntityType(
			$definition,
			\Drupal::service('entity_field.manager')->getFieldStorageDefinitions('entity_pane'),
		);
		self::assertFalse($schema->tableExists('entity_pane_rows'));
		$schema->createTable('entity_pane_rows', drupal_get_schema('entity_pane_rows'));
		$updates->uninstallEntityType($definition);
		self::assertTrue($schema->tableExists('entity_pane_rows'));
	}

	public function testFieldsAttachToADeclaredTypeAndFollowItsRows(): void
	{
		$database = \Drupal::database();
		$database->schema()->createTable('entity_pane_rows', drupal_get_schema('entity_pane_rows'));
		foreach ([['field_line', 'string', 1], ['field_about', 'entity_reference', -1]] as $spec) {
			field_create_field([
				'field_name' => $spec[0],
				'type' => $spec[1],
				'cardinality' => $spec[2],
				'settings' => $spec[1] === 'entity_reference' ? ['target_type' => 'user'] : [],
			]);
			field_create_instance([
				'field_name' => $spec[0],
				'entity_type' => 'entity_pane',
				'bundle' => 'text',
				'label' => $spec[0],
			]);
		}
		self::assertEqualsCanonicalizing(
			['field_line', 'field_about'],
			array_keys(field_info_instances('entity_pane', 'text')),
		);

		$pid = (int) $database
			->insert('entity_pane_rows')
			->fields(['kind' => 'text'])
			->execute();
		$pane = (object) [
			'pid' => $pid,
			'kind' => 'text',
			'field_line' => [LANGUAGE_NONE => [['value' => 'first']]],
			'field_about' => [LANGUAGE_NONE => [['target_id' => 1], ['target_id' => 2]]],
		];
		field_attach_insert('entity_pane', $pane);

		$loaded = entity_load('entity_pane', [$pid])[$pid];
		self::assertSame(
			['entity_pane', FIELD_LOAD_CURRENT, []],
			$GLOBALS['entity_declared_example_loaded'],
		);
		self::assertSame('first', $loaded->field_line[LANGUAGE_NONE][0]['value']);
		self::assertEquals([1, 2], array_column($loaded->field_about[LANGUAGE_NONE], 'target_id'));

		// a field the object does not carry keeps what is stored
		field_attach_update(
			'entity_pane',
			(object) [
				'pid' => $pid,
				'kind' => 'text',
				'field_line' => [LANGUAGE_NONE => [['value' => 'second']]],
			],
		);
		$loaded = entity_load('entity_pane', [$pid], [], true)[$pid];
		self::assertSame('second', $loaded->field_line[LANGUAGE_NONE][0]['value']);
		self::assertCount(2, $loaded->field_about[LANGUAGE_NONE]);
		self::assertSame(
			[['value' => 'second']],
			field_get_items('entity_pane', $loaded, 'field_line'),
		);

		field_attach_update(
			'entity_pane',
			(object) ['pid' => $pid, 'kind' => 'text', 'field_about' => []],
		);
		self::assertSame([], entity_load('entity_pane', [$pid], [], true)[$pid]->field_about);

		$repository = \Drupal::service('entity_display.repository');
		$repository
			->getFormDisplay('entity_pane', 'text')
			->setComponent('field_line', ['type' => 'string_textfield'])
			->save();
		$repository
			->getViewDisplay('entity_pane', 'text')
			->setComponent('field_line', ['type' => 'string'])
			->save();

		$built = field_attach_view('entity_pane', $loaded, 'full');
		self::assertSame('second', $built['field_line'][0]['#context']['value']);

		$form = [];
		$form_state = new ArrayAccessFormState();
		field_attach_form('entity_pane', $loaded, $form, $form_state);
		self::assertSame('second', $form['field_line']['widget'][0]['value']['#default_value']);
		$form_state->setValue('field_line', [['value' => 'typed']]);
		field_attach_submit('entity_pane', $loaded, $form, $form_state);
		self::assertSame('typed', $loaded->field_line[LANGUAGE_NONE][0]['value']);

		field_attach_delete('entity_pane', $loaded);
		$fresh = (object) ['pid' => $pid, 'kind' => 'text'];
		field_attach_load('entity_pane', [$pid => $fresh]);
		self::assertSame([], $fresh->field_line);
	}

	public function testADeclarationNamedLikeADrupalElevenTypeIsIgnored(): void
	{
		self::assertSame('Content', entity_get_info('node')['label']);
	}

	public function testATypeDeclaredWithHookEntityInfoLoadsThroughItsControllerClass(): void
	{
		$database = \Drupal::database();
		$database
			->schema()
			->createTable('entity_declared_rows', drupal_get_schema('entity_declared_rows'));
		foreach (['one', 'two', 'three'] as $name) {
			$database
				->insert('entity_declared_rows')
				->fields(['name' => $name])
				->execute();
		}

		$some = entity_load('entity_declared', [3, 1]);
		self::assertSame([3, 1], array_keys($some));
		self::assertSame('three', $some[3]->name);
		self::assertTrue($some[1]->hooked);
		self::assertSame(
			['two'],
			array_column(entity_load('entity_declared', false, ['name' => 'two']), 'name'),
		);
		self::assertCount(3, entity_load('entity_declared'));
		self::assertSame('two', entity_load('entity_declared', 2)[2]->name);
		self::assertSame('one', entity_load_unchanged('entity_declared', 1)->name);
	}

	public function testReadingInstancesByConditionAnswersAFlatList(): void
	{
		foreach (['field_note', 'field_other'] as $name) {
			FieldStorageConfig::create([
				'field_name' => $name,
				'entity_type' => 'node',
				'type' => 'string',
			])->save();
			FieldConfig::create([
				'field_name' => $name,
				'entity_type' => 'node',
				'bundle' => 'page',
			])->save();
		}

		$all = field_read_instances(['entity_type' => 'node']);
		self::assertCount(2, $all);
		self::assertSame(
			'field_note',
			field_read_instances(['field_name' => 'field_note'])[0]['field_name'],
		);
		self::assertSame([], field_read_instances(['entity_type' => 'file']));
		self::assertSame([], field_read_instances(['bundle' => 'article']));
		self::assertCount(2, field_read_instances());
	}

	public function testReadingInstancesByAnUnknownConditionAnswersNothingAndIsRecorded(): void
	{
		CompatibilityRecord::reset();

		self::assertSame([], field_read_instances(['data' => 'a:0:{}']));
		self::assertStringContainsString(
			'data',
			array_column(CompatibilityRecord::all(), 'detail', 'shim')['field_read_instances()'],
		);
		self::assertSame([], field_read_instances(['deleted' => 1]));
		self::assertStringContainsString(
			'deleted instances',
			array_column(CompatibilityRecord::all(), 'detail', 'shim')['field_read_instances()'],
		);
	}

	public function testStreamWrappersAreListedByFilter(): void
	{
		$all = file_get_stream_wrappers();
		self::assertArrayHasKey('public', $all);
		self::assertArrayHasKey('temporary', $all);
		self::assertSame(
			['public', 'temporary'],
			array_values(
				array_intersect(array_keys(file_get_stream_wrappers(STREAM_WRAPPERS_LOCAL)), [
					'public',
					'temporary',
				]),
			),
		);
		self::assertSame(
			[],
			array_diff_key(file_get_stream_wrappers(STREAM_WRAPPERS_VISIBLE), $all),
		);
	}

	public function testStreamWrappersCarryTheNameAndDescriptionDrupalSevenGave(): void
	{
		$public = file_get_stream_wrappers()['public'];

		self::assertNotSame('', (string) $public['name']);
		self::assertArrayHasKey('description', $public);
	}
}

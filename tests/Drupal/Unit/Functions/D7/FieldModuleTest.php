<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

require_once dirname(__DIR__, 5) . '/src/Drupal/functions/field.php';

require_once dirname(__DIR__, 5) . '/vendor/drupal/core/modules/comment/src/CommentInterface.php';
require_once dirname(__DIR__, 3) . '/Utils/search-index-interface.php';

spl_autoload_register(static function (string $class): void {
	foreach (['image', 'system', 'update', 'field', 'file'] as $module) {
		$prefix = 'Drupal\\' . $module . '\\';
		if (str_starts_with($class, $prefix)) {
			$path =
				dirname(__DIR__, 5) .
				'/vendor/drupal/core/modules/' .
				$module .
				'/src/' .
				str_replace('\\', '/', substr($class, strlen($prefix))) .
				'.php';
			if (is_file($path)) {
				require $path;
			}
			return;
		}
	}
});

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\Display\EntityDisplayInterface;
use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityConstraintViolationList;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Entity\EntityViewBuilder;
use Drupal\Core\Entity\EntityViewBuilderInterface;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldConfigBase;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Field\FieldTypePluginManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\Core\TypedData\OptionsProviderInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\FieldConfigInterface;
use Drupal\field\FieldStorageConfigInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupflare\Anachron\Drupal\Field\FieldValidationException;
use Drupflare\Anachron\Drupal\Field\LegacyFieldInstance;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\ConstraintViolationInterface;

final class FieldModuleTest extends TestCase
{
	private const ENTITY_TYPES = [
		FieldConfig::class => 'field_config',
		FieldStorageConfig::class => 'field_storage_config',
		EntityViewDisplay::class => 'entity_view_display',
		NodeType::class => 'node_type',
		Node::class => 'node',
		Vocabulary::class => 'taxonomy_vocabulary',
	];

	private string $tempRoot = '';

	public static function setUpBeforeClass(): void
	{
		require_once dirname(__DIR__, 5) . '/vendor/drupal/core/includes/common.inc';
	}

	protected function setUp(): void
	{
		CompatibilityRecord::reset();
	}

	protected function tearDown(): void
	{
		if ($this->tempRoot !== '') {
			@unlink($this->tempRoot . '/config/install/image.style.anachron_tail.yml');
			@rmdir($this->tempRoot . '/config/install');
			@rmdir($this->tempRoot . '/config');
			@rmdir($this->tempRoot);
		}
	}

	public function testFieldCacheClearClearsFieldAndEntityDefinitions(): void
	{
		$fields = $this->createMock(EntityFieldManagerInterface::class);
		$fields->expects($this->exactly(2))->method('clearCachedFieldDefinitions');
		$bundles = $this->createMock(EntityTypeBundleInfoInterface::class);
		$bundles->expects($this->exactly(3))->method('clearCachedBundles');
		$types = $this->wire(
			[],
			[
				'entity_field.manager' => $fields,
				'entity_type.bundle.info' => $bundles,
			],
		);
		$types->expects($this->exactly(3))->method('clearCachedDefinitions');

		field_cache_clear();
		field_info_cache_clear();
		entity_info_cache_clear();
	}

	public function testFieldAttachCreateBundleClearsCachesAndNotesTheChange(): void
	{
		$fields = $this->createMock(EntityFieldManagerInterface::class);
		$fields->expects($this->once())->method('clearCachedFieldDefinitions');
		$this->wire([], ['entity_field.manager' => $fields]);

		field_attach_create_bundle('node', 'page');
		$entry = CompatibilityRecord::all()[0];
		$this->assertSame('field_attach_create_bundle()', $entry['shim']);
		$this->assertSame(CompatibilityRecord::CHANGED, $entry['outcome']);
	}

	public function testFieldInfoFieldMapAndBundlesListBundlesByType(): void
	{
		$storages = $this->createMock(EntityStorageInterface::class);
		$storages->method('loadMultiple')->willReturn(['node.field_x' => $this->fieldStorage()]);
		$info = $this->createMock(EntityTypeBundleInfoInterface::class);
		$info
			->method('getBundleInfo')
			->with('node')
			->willReturn(['page' => ['label' => 'Basic page']]);
		$this->wire(
			['field_storage_config' => $storages],
			['entity_type.bundle.info' => $info],
			['node' => $this->createMock(EntityTypeInterface::class)],
		);

		$this->assertSame(
			['field_x' => ['type' => 'text', 'bundles' => ['node' => ['page']]]],
			field_info_field_map(),
		);
		$this->assertSame(['page' => ['label' => 'Basic page']], field_info_bundles('node'));
		$this->assertSame([], field_info_bundles('missing'));
	}

	public function testFieldReadFieldAndFieldsFilterByBundle(): void
	{
		$storages = $this->createMock(EntityStorageInterface::class);
		$storages->method('loadMultiple')->willReturn(['node.field_x' => $this->fieldStorage()]);
		$this->wire(['field_storage_config' => $storages]);

		$this->assertSame('field_x', field_read_field('field_x')['field_name']);
		$this->assertFalse(field_read_field('field_missing'));
		$this->assertSame(
			['field_x'],
			array_keys(field_read_fields(['entity_type' => 'node', 'bundle' => 'page'])),
		);
		$this->assertSame([], field_read_fields(['entity_type' => 'node', 'bundle' => 'article']));
	}

	public function testFieldReadFieldsRefusesAnUnreadCondition(): void
	{
		$this->assertSame([], field_read_fields(['storage_type' => 'field_sql_storage']));
		$this->assertSame('field_read_fields()', CompatibilityRecord::all()[0]['shim']);
		$this->assertSame(CompatibilityRecord::REFUSED, CompatibilityRecord::all()[0]['outcome']);
		$this->assertSame([], field_read_fields(['deleted' => 1]));
	}

	public function testFieldDeleteFieldDeletesConfigsAndStorages(): void
	{
		$config = $this->createMock(FieldConfigInterface::class);
		$configs = $this->createMock(EntityStorageInterface::class);
		$configs
			->method('loadByProperties')
			->with(['field_name' => 'field_x'])
			->willReturn([$config]);
		$configs
			->expects($this->once())
			->method('delete')
			->with([$config]);
		$storages = $this->createMock(EntityStorageInterface::class);
		$storages->method('loadByProperties')->willReturn([]);
		$storages->expects($this->once())->method('delete')->with([]);
		$this->wire(['field_config' => $configs, 'field_storage_config' => $storages]);

		field_delete_field('field_x');
	}

	public function testFieldDeleteInstanceRemovesTheConfig(): void
	{
		$config = $this->createMock(FieldConfigInterface::class);
		$config->method('id')->willReturn('node.page.field_x');
		$config->expects($this->once())->method('delete');
		$other = $this->createMock(FieldConfigInterface::class);
		$other->method('id')->willReturn('node.article.field_x');
		$configs = $this->createMock(EntityStorageInterface::class);
		$configs->method('load')->with('node.page.field_x')->willReturn($config);
		$configs->method('loadByProperties')->willReturn([$config, $other]);
		$this->wire(['field_config' => $configs]);

		field_delete_instance(
			['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'field_x'],
			false,
		);
	}

	public function testFieldDeleteInstanceKeepsTheStorageWithoutCleanup(): void
	{
		$config = $this->createMock(FieldConfigInterface::class);
		$config->method('id')->willReturn('node.page.field_x');
		$config->expects($this->once())->method('delete');
		$configs = $this->createMock(EntityStorageInterface::class);
		$configs->method('load')->willReturn($config);
		$configs->method('loadByProperties')->willReturn([$config]);
		$storage = $this->createMock(FieldStorageConfigInterface::class);
		$storage
			->expects($this->once())
			->method('set')
			->with('persist_with_no_fields', true)
			->willReturnSelf();
		$storage->expects($this->once())->method('save');
		$storages = $this->createMock(EntityStorageInterface::class);
		$storages->method('load')->with('node.field_x')->willReturn($storage);
		$this->wire(['field_config' => $configs, 'field_storage_config' => $storages]);

		field_delete_instance(
			['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'field_x'],
			false,
		);
	}

	public function testFieldUpdateFieldMergesSettingsAndSavesTheStorage(): void
	{
		$storage = $this->createMock(FieldStorageConfigInterface::class);
		$storage->method('getType')->willReturn('text');
		$storage->method('getSettings')->willReturn(['max_length' => 255]);
		$storage
			->expects($this->once())
			->method('setSettings')
			->with([
				'max_length' => 255,
				'rows' => 4,
			]);
		$storage->expects($this->once())->method('setCardinality')->with(3);
		$storage->expects($this->once())->method('save');
		$storages = $this->createMock(EntityStorageInterface::class);
		$storages
			->method('loadByProperties')
			->with(['field_name' => 'field_x'])
			->willReturn([$storage]);
		$this->wire(['field_storage_config' => $storages]);

		field_update_field([
			'field_name' => 'field_x',
			'type' => 'text',
			'settings' => ['rows' => 4],
			'cardinality' => 3,
		]);
	}

	public function testFieldUpdateFieldRefusesATypeChange(): void
	{
		$storage = $this->createMock(FieldStorageConfigInterface::class);
		$storage->method('getType')->willReturn('text');
		$storage->expects($this->never())->method('save');
		$storages = $this->createMock(EntityStorageInterface::class);
		$storages->method('loadByProperties')->willReturn([$storage]);
		$this->wire(['field_storage_config' => $storages]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage("Cannot change an existing field's type.");
		field_update_field(['field_name' => 'field_x', 'type' => 'number_integer']);
	}

	public function testFieldUpdateFieldThrowsForMissingField(): void
	{
		$storages = $this->createMock(EntityStorageInterface::class);
		$storages->method('loadByProperties')->willReturn([]);
		$this->wire(['field_storage_config' => $storages]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Attempt to update a non-existent field.');
		field_update_field(['field_name' => 'field_x']);
	}

	public function testFieldUpdateInstanceWritesConfigAndDisplays(): void
	{
		$config = $this->createMock(FieldConfigBase::class);
		$config->expects($this->once())->method('setLabel')->with('Body');
		$config->expects($this->once())->method('setRequired')->with(true);
		$config
			->expects($this->once())
			->method('setSettings')
			->with(['rows' => 5]);
		$config->expects($this->once())->method('save');
		$configs = $this->createMock(EntityStorageInterface::class);
		$configs->method('load')->with('node.page.body')->willReturn($config);

		$form = $this->createMock(EntityDisplayInterface::class);
		$form
			->expects($this->once())
			->method('setComponent')
			->with('body', [
				'type' => 'text_textarea',
				'settings' => [],
				'weight' => 3,
			]);
		$form->expects($this->once())->method('save');
		$view = $this->createMock(EntityDisplayInterface::class);
		$view
			->expects($this->once())
			->method('setComponent')
			->with('body', [
				'type' => 'text_default',
				'label' => 'hidden',
				'settings' => [],
				'weight' => 0,
			]);
		$view->method('isNew')->willReturn(true);
		$view->expects($this->once())->method('disable');
		$view->expects($this->once())->method('save');
		$repository = $this->createMock(EntityDisplayRepositoryInterface::class);
		$repository->method('getFormDisplay')->with('node', 'page')->willReturn($form);
		$repository->method('getViewDisplay')->with('node', 'page', 'teaser')->willReturn($view);
		$this->wire(['field_config' => $configs], ['entity_display.repository' => $repository]);

		field_update_instance([
			'entity_type' => 'node',
			'bundle' => 'page',
			'field_name' => 'body',
			'label' => 'Body',
			'required' => 1,
			'settings' => ['rows' => 5],
			'widget' => ['type' => 'text_textarea', 'weight' => 3],
			'display' => ['teaser' => ['type' => 'text_default']],
		]);
	}

	public function testFieldUpdateInstanceRemovesTheFormComponentOfAHiddenWidget(): void
	{
		$config = $this->createMock(FieldConfigBase::class);
		$configs = $this->createMock(EntityStorageInterface::class);
		$configs->method('load')->with('node.page.body')->willReturn($config);
		$form = $this->createMock(EntityDisplayInterface::class);
		$form->expects($this->never())->method('setComponent');
		$form->expects($this->once())->method('removeComponent')->with('body');
		$form->expects($this->once())->method('save');
		$repository = $this->createMock(EntityDisplayRepositoryInterface::class);
		$repository->method('getFormDisplay')->with('node', 'page')->willReturn($form);
		$this->wire(['field_config' => $configs], ['entity_display.repository' => $repository]);

		field_update_instance([
			'entity_type' => 'node',
			'bundle' => 'page',
			'field_name' => 'body',
			'widget' => ['type' => 'hidden'],
		]);
	}

	public function testFieldUpdateInstanceThrowsForMissingInstance(): void
	{
		$configs = $this->createMock(EntityStorageInterface::class);
		$configs->method('load')->willReturn(null);
		$this->wire(['field_config' => $configs]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage(
			"Attempt to update field body on bundle page that doesn't exist.",
		);
		field_update_instance([
			'entity_type' => 'node',
			'bundle' => 'page',
			'field_name' => 'body',
		]);
	}

	public function testFieldUpdateInstancePersistsTheWholeCopyOfAnInstance(): void
	{
		$config = $this->fieldConfig('page', 'body', 'Old label', ['gone' => 'y']);
		$config->expects($this->once())->method('setLabel')->with('New label');
		$config
			->expects($this->once())
			->method('setThirdPartySetting')
			->with('field', 'custom', 'x');
		$config->expects($this->once())->method('unsetThirdPartySetting')->with('field', 'gone');
		$config->expects($this->once())->method('save');
		$this->wireInstances(['node.page.body' => $config]);

		$instance = field_info_instance('node', 'body', 'page');
		$instance['label'] = 'New label';
		$instance['custom'] = 'x';
		unset($instance['gone']);
		field_update_instance($instance);
	}

	public function testFieldViewModeSettingsReportsOnlyEnabledDisplays(): void
	{
		$repository = $this->createMock(EntityDisplayRepositoryInterface::class);
		$repository
			->method('getViewModeOptionsByBundle')
			->with('node', 'page')
			->willReturn(['teaser' => 'Teaser', 'full' => 'Full']);
		$teaser = $this->createMock(EntityDisplayInterface::class);
		$teaser->method('status')->willReturn(true);
		$displays = $this->createMock(EntityStorageInterface::class);
		$displays
			->method('load')
			->willReturnMap([['node.page.teaser', $teaser], ['node.page.full', null]]);
		$this->wire(
			['entity_view_display' => $displays],
			['entity_display.repository' => $repository],
		);

		$this->assertSame(
			[
				'teaser' => ['custom_settings' => true],
				'full' => ['custom_settings' => false],
			],
			field_view_mode_settings('node', 'page'),
		);
	}

	public function testFieldGetItemsReadsTheEntityLanguageAndAnAbsentTranslation(): void
	{
		$list = $this->createMock(FieldItemListInterface::class);
		$list->method('getValue')->willReturn([['value' => 'Hello']]);
		$entity = $this->contentEntity('en');
		$entity->method('hasField')->willReturn(true);
		$entity->method('get')->with('field_x')->willReturn($list);

		$this->assertSame([['value' => 'Hello']], field_get_items('node', $entity, 'field_x'));
		$this->assertFalse(field_get_items('node', $entity, 'field_x', 'fr'));
		$this->assertFalse(field_get_items('node', null, 'field_x'));
	}

	public function testFieldViewFieldRendersTheViewMode(): void
	{
		$list = $this->createMock(FieldItemListInterface::class);
		$list
			->expects($this->once())
			->method('view')
			->with('teaser')
			->willReturn(['#theme' => 'field']);
		$entity = $this->contentEntity('en');
		$entity->method('hasField')->willReturnMap([['field_x', true], ['field_missing', false]]);
		$entity->method('get')->with('field_x')->willReturn($list);
		$this->wire();

		$this->assertSame(
			['#theme' => 'field'],
			field_view_field('node', $entity, 'field_x', 'teaser'),
		);
		$this->assertSame([], field_view_field('node', $entity, 'field_missing', 'teaser'));
	}

	public function testFieldViewFieldPassesASettingsArrayToTheItemList(): void
	{
		$items = $this->createMock(FieldItemListInterface::class);
		$items
			->expects($this->once())
			->method('view')
			->with(['label' => 'hidden'])
			->willReturn(['#label' => 'x']);
		$entity = $this->createMock(ContentEntityInterface::class);
		$entity->method('hasField')->with('field_x')->willReturn(true);
		$entity->method('get')->with('field_x')->willReturn($items);
		$this->wire();

		$this->assertSame(
			['#label' => 'x'],
			field_view_field('node', $entity, 'field_x', ['label' => 'hidden']),
		);
	}

	public function testFieldAttachViewKeepsTheFieldKeys(): void
	{
		$entity = $this->contentEntity('en');
		$entity
			->method('getFieldDefinitions')
			->willReturn(['body' => $this->createMock(FieldStorageConfigInterface::class)]);
		$builder = $this->createMock(EntityViewBuilderInterface::class);
		$builder
			->method('view')
			->with($entity, 'teaser')
			->willReturn([
				'body' => ['#theme' => 'field'],
				'links' => ['#markup' => 'x'],
				'#cache' => [],
			]);
		$types = $this->wire();
		$types->method('getViewBuilder')->with('node')->willReturn($builder);

		$this->assertSame(
			['body' => ['#theme' => 'field']],
			field_attach_view('node', $entity, 'teaser'),
		);
	}

	public function testFieldAccessDeniesWithoutAnEntityAndAsksTheFieldItemList(): void
	{
		$account = $this->createMock(AccountInterface::class);
		$list = $this->createMock(FieldItemListInterface::class);
		$list->expects($this->once())->method('access')->with('view', $account)->willReturn(true);
		$entity = $this->createMock(FieldableEntityInterface::class);
		$entity->method('hasField')->willReturn(true);
		$entity->method('get')->willReturn($list);
		$this->wire();

		$field = ['field_name' => 'field_x'];
		$this->assertFalse(field_access('view', $field, 'node'));
		$this->assertTrue(field_access('view', $field, 'node', $entity, $account));
		$this->assertFalse(field_access('delete', $field, 'node', $entity, $account));
	}

	public function testFieldIsTranslatableNeedsTheFieldAndATranslatableEntityType(): void
	{
		$translatable = $this->createMock(EntityTypeInterface::class);
		$translatable->method('isTranslatable')->willReturn(true);
		$plain = $this->createMock(EntityTypeInterface::class);
		$plain->method('isTranslatable')->willReturn(false);
		$this->wire([], [], ['node' => $translatable, 'user' => $plain]);

		$this->assertTrue(field_is_translatable('node', ['translatable' => true]));
		$this->assertFalse(field_is_translatable('node', ['translatable' => false]));
		$this->assertFalse(field_is_translatable('user', ['translatable' => true]));
	}

	public function testFieldFilterXssKeepsTheAllowedTags(): void
	{
		$this->assertSame(
			'<em>a</em>balert(1)',
			field_filter_xss('<em>a</em><h1>b</h1><script>alert(1)</script>'),
		);
	}

	public function testFieldExtractBundleReturnsTheBundleName(): void
	{
		$node = $this->createMock(EntityTypeInterface::class);
		$this->wire([], [], ['node' => $node]);
		$bundle = $this->createMock(ConfigEntityInterface::class);
		$bundle->method('id')->willReturn('article');

		$this->assertSame('page', field_extract_bundle('node', 'page'));
		$this->assertSame('article', field_extract_bundle('node', $bundle));
	}

	public function testColumnNameJoinsTheFieldAndTheColumn(): void
	{
		$this->assertSame('field_x_value', _field_sql_storage_columnname('field_x', 'value'));
		$this->assertSame('deleted', _field_sql_storage_columnname('field_x', 'deleted'));
	}

	public function testSqlStorageTableNamesKeepTheDrupal7Names(): void
	{
		$this->wire();

		$field = ['id' => 7, 'field_name' => 'field_x', 'deleted' => false];
		$this->assertSame('field_data_field_x', _field_sql_storage_tablename($field));
		$this->assertSame('field_revision_field_x', _field_sql_storage_revision_tablename($field));
		$deleted = ['id' => 7, 'field_name' => 'field_x', 'deleted' => true];
		$this->assertSame('field_deleted_data_7', _field_sql_storage_tablename($deleted));
		$this->assertSame(
			'field_deleted_revision_7',
			_field_sql_storage_revision_tablename($deleted),
		);
	}

	public function testSqlStorageTableNamesFollowTheDedicatedTableOfTheEntityType(): void
	{
		$mapping = $this->createMock(DefaultTableMapping::class);
		$mapping->method('getDedicatedDataTableName')->willReturn('node__field_x');
		$mapping->method('getDedicatedRevisionTableName')->willReturn('node_revision__field_x');
		$storage = $this->createMock(SqlContentEntityStorage::class);
		$storage->method('getTableMapping')->willReturn($mapping);
		$definitions = $this->createMock(EntityFieldManagerInterface::class);
		$definitions
			->method('getFieldStorageDefinitions')
			->with('node')
			->willReturn(['field_x' => $this->createMock(FieldStorageDefinitionInterface::class)]);
		$this->wire(['node' => $storage], ['entity_field.manager' => $definitions]);

		$field = ['field_name' => 'field_x', 'deleted' => false, 'bundles' => ['node' => ['page']]];
		$this->assertSame('node__field_x', _field_sql_storage_tablename($field));
		$this->assertSame('node_revision__field_x', _field_sql_storage_revision_tablename($field));
	}

	public function testFieldFormStateRoundTripsThroughTheWidgetHelpers(): void
	{
		$state = [
			'field' => ['type' => 'text'],
			'instance' => 'instance-x',
			'items_count' => 0,
			'array_parents' => [],
			'errors' => [],
		];
		$form_state = [];
		field_form_set_state(['form'], 'body', 'en', $form_state, $state);

		$this->assertSame($state, field_form_get_state(['form'], 'body', 'en', $form_state));
		$this->assertNull(field_form_get_state(['form'], 'body', 'fr', $form_state));

		$element = ['#field_parents' => ['form'], '#field_name' => 'body', '#language' => 'en'];
		$this->assertSame(['type' => 'text'], field_widget_field($element, $form_state));
		$this->assertSame('instance-x', field_widget_instance($element, $form_state));
		$french = ['#field_name' => 'body', '#language' => 'fr'];
		$this->assertNull(field_widget_field($french, $form_state));
	}

	public function testFieldAttachFormBuildsTheWidgetsAndStoresEachFieldState(): void
	{
		$entity = $this->contentEntity('en');
		$entity->method('bundle')->willReturn('page');
		$display = $this->createMock(EntityFormDisplayInterface::class);
		$configs = $this->createMock(EntityStorageInterface::class);
		$configs->method('loadMultiple')->willReturn([$this->instanceConfig('body')]);
		$storages = $this->createMock(EntityStorageInterface::class);
		$storages->method('loadMultiple')->willReturn(['node.body' => $this->fieldStorage('body')]);
		$calls = [];
		$this->wire(
			['field_config' => $configs, 'field_storage_config' => $storages],
			[
				'entity_display.repository' => $this->formDisplayFor('page', $display),
				'module_handler' => $this->recordingHandler($calls),
				'language_manager' => $this->languages('en'),
			],
		);
		$form = [];
		$form_state = [];

		field_attach_form('node', $entity, $form, $form_state, 'en');

		$this->assertSame(['node', 'page'], [$form['#entity_type'], $form['#bundle']]);
		$element = ['#field_parents' => [], '#field_name' => 'body', '#language' => 'en'];
		$this->assertSame('body', field_widget_field($element, $form_state)['field_name']);
		$instance = field_widget_instance($element, $form_state);
		$this->assertInstanceOf(LegacyFieldInstance::class, $instance);
		$this->assertSame([], $calls);
	}

	public function testFieldBehaviorsWidgetGivesEveryWidgetTheDefaultBehaviour(): void
	{
		$widgets = $this->createMock(PluginManagerInterface::class);
		$widgets->method('getDefinitions')->willReturn([]);
		$this->wire(
			[],
			[
				'plugin.manager.field.widget' => $widgets,
				'plugin.manager.field.field_type' => $this->createMock(
					FieldTypePluginManagerInterface::class,
				),
				'plugin.manager.field.formatter' => $this->createMock(
					PluginManagerInterface::class,
				),
			],
		);

		$instance = ['widget' => ['type' => 'text_textarea']];
		$this->assertSame(
			FIELD_BEHAVIOR_DEFAULT,
			field_behaviors_widget(FIELD_BEHAVIOR_CUSTOM, $instance),
		);
	}

	public function testFieldAttachRenameBundleMovesTheFieldsAndTheSettings(): void
	{
		$config = $this->instanceConfig('body');
		$config->method('toArray')->willReturn([
			'id' => 'node.page.body',
			'uuid' => 'uuid-1',
			'field_name' => 'body',
			'bundle' => 'page',
		]);
		$config->expects($this->once())->method('delete');
		$created = $this->createMock(FieldConfigBase::class);
		$created->expects($this->once())->method('save');
		$configs = $this->createMock(EntityStorageInterface::class);
		$configs->method('loadMultiple')->willReturn([$config]);
		$configs
			->expects($this->once())
			->method('create')
			->with(
				$this->callback(
					static fn(array $values): bool => $values['bundle'] === 'article' &&
						!isset($values['id']),
				),
			)
			->willReturn($created);
		$state = $this->createMock(StateInterface::class);
		$state
			->method('get')
			->willReturnCallback(
				static fn(string $key, mixed $default = null): mixed => $key ===
				'field_bundle_settings_node__page'
					? ['view_modes' => ['teaser' => 1]]
					: $default,
			);
		$state
			->expects($this->once())
			->method('set')
			->with('field_bundle_settings_node__article', ['view_modes' => ['teaser' => 1]]);
		$state->expects($this->once())->method('delete')->with('field_bundle_settings_node__page');
		$this->wire(
			['field_config' => $configs],
			[
				'state' => $state,
				'database' => $this->createMock(Connection::class),
				'module_handler' => $this->moduleHandler(),
			],
		);

		field_attach_rename_bundle('node', 'page', 'article');
	}

	public function testFieldAttachPreprocessAddsEachFieldsItemsToTheVariables(): void
	{
		$entity = $this->contentEntity('en');
		$entity->method('bundle')->willReturn('page');
		$entity->method('hasField')->willReturn(true);
		$entity
			->method('get')
			->willReturnMap([
				['body', $this->fieldValues([['value' => 'Hi']])],
				['summary', $this->fieldValues([])],
				['shared', $this->fieldValues([['value' => 'Shared']])],
			]);
		$configs = $this->createMock(EntityStorageInterface::class);
		$configs
			->method('loadMultiple')
			->willReturn([
				$this->instanceConfig('body'),
				$this->instanceConfig('summary'),
				$this->instanceConfig('shared'),
			]);
		$this->wire(
			['field_config' => $configs],
			[
				'module_handler' => $this->moduleHandler(),
				'theme.manager' => $this->createMock(ThemeManagerInterface::class),
			],
		);
		$variables = [];

		field_attach_preprocess(
			'node',
			$entity,
			[
				'body' => ['#language' => 'en'],
				'summary' => ['#language' => 'en'],
				'shared' => ['#language' => LANGUAGE_NONE],
				'links' => [],
			],
			$variables,
		);

		$this->assertSame(
			[
				'body' => [['value' => 'Hi']],
				'summary' => null,
				'shared' => [['value' => 'Shared']],
			],
			$variables,
		);
	}

	public function testFieldInfoFieldByIdFindsTheStorageByItsId(): void
	{
		$storages = $this->createMock(EntityStorageInterface::class);
		$storages->method('loadMultiple')->willReturn(['node.field_x' => $this->fieldStorage()]);
		$this->wire(['field_storage_config' => $storages]);

		$this->assertSame('field_x', field_info_field_by_id('node.field_x')['field_name']);
		$this->assertNull(field_info_field_by_id('node.field_missing'));
		$this->assertNull(field_info_field_by_id(7));
	}

	public function testFieldValidLanguageKeepsAnEnabledLanguageAndFallsBack(): void
	{
		$english = $this->createMock(LanguageInterface::class);
		$english->method('getId')->willReturn('en');
		$french = $this->createMock(LanguageInterface::class);
		$french->method('getId')->willReturn('fr');
		$languages = $this->createMock(LanguageManagerInterface::class);
		$languages->method('getLanguages')->willReturn(['en' => $english, 'fr' => $french]);
		$languages->method('getDefaultLanguage')->willReturn($english);
		$languages->method('getCurrentLanguage')->willReturn($french);
		$this->wire([], ['language_manager' => $languages]);

		$this->assertSame('fr', field_valid_language('fr'));
		$this->assertSame('en', field_valid_language('xx'));
		$this->assertSame('fr', field_valid_language('xx', false));
	}

	public function testFieldAvailableLanguagesIsLanguageNoneUnlessTheFieldIsTranslatable(): void
	{
		$definition = $this->createMock(EntityTypeInterface::class);
		$definition->method('isTranslatable')->willReturn(true);
		$english = $this->createMock(LanguageInterface::class);
		$french = $this->createMock(LanguageInterface::class);
		$languages = $this->createMock(LanguageManagerInterface::class);
		$languages->method('getLanguages')->willReturn(['en' => $english, 'fr' => $french]);
		$this->wire(
			[],
			[
				'language_manager' => $languages,
				'module_handler' => $this->createMock(ModuleHandlerInterface::class),
				'theme.manager' => $this->createMock(ThemeManagerInterface::class),
			],
			['node' => $definition],
		);

		$this->assertSame(
			[LANGUAGE_NONE],
			field_available_languages('node', ['translatable' => false]),
		);
		$this->assertSame(
			['en', 'fr'],
			field_available_languages('node', ['translatable' => true]),
		);
	}

	public function testFieldLanguageShowsAFieldInTheLanguageItHasValuesIn(): void
	{
		$entity = $this->contentEntity('en');
		$entity->method('bundle')->willReturn('page');
		$entity->method('hasField')->willReturn(true);
		$entity
			->method('get')
			->willReturnMap([
				['body', $this->fieldValues([['value' => 'Hi']])],
				['summary', $this->fieldValues([])],
			]);
		$configs = $this->createMock(EntityStorageInterface::class);
		$configs
			->method('loadMultiple')
			->willReturn([$this->instanceConfig('body'), $this->instanceConfig('summary')]);
		$this->wire(['field_config' => $configs], ['language_manager' => $this->languages('en')]);

		$this->assertSame('en', field_language('node', $entity, 'body', 'en'));
		$this->assertSame(LANGUAGE_NONE, field_language('node', $entity, 'summary', 'en'));
		$this->assertSame(
			['body' => 'en', 'summary' => LANGUAGE_NONE],
			field_language('node', $entity, null, 'en'),
		);
	}

	public function testListAllowedValuesReadsTheSettingAndCachesIt(): void
	{
		$this->wire();
		$field = ['id' => 901, 'settings' => ['allowed_values' => ['a' => 'A']]];

		$this->assertSame(['a' => 'A'], list_allowed_values($field));
		$field['settings']['allowed_values'] = ['b' => 'B'];
		$this->assertSame(['a' => 'A'], list_allowed_values($field));
	}

	public function testFieldBundleSettingsReadsAndWritesTheBundleVariable(): void
	{
		$state = $this->createMock(StateInterface::class);
		$state
			->method('get')
			->willReturnCallback(
				static fn(string $name, mixed $default = null): mixed => $name ===
				'field_bundle_settings_node__page'
					? ['view_modes' => ['teaser' => 1]]
					: $default,
			);
		$state
			->expects($this->once())
			->method('set')
			->with('field_bundle_settings_node__article', ['x' => 1]);
		$this->wire([], ['state' => $state]);

		$this->assertSame(
			[
				'view_modes' => ['teaser' => 1],
				'extra_fields' => ['form' => [], 'display' => []],
			],
			field_bundle_settings('node', 'page'),
		);
		$this->assertNull(field_bundle_settings('node', 'article', ['x' => 1]));
	}

	public function testFieldAttachDeleteBundleDeletesItsInstancesAndSettings(): void
	{
		$config = $this->instanceConfig('body');
		$config->expects($this->once())->method('delete');
		$configs = $this->createMock(EntityStorageInterface::class);
		$configs->method('loadMultiple')->willReturn([$config]);
		$configs->method('load')->with('node.page.body')->willReturn($config);
		$configs->method('loadByProperties')->willReturn([$config]);
		$state = $this->createMock(StateInterface::class);
		$state->expects($this->once())->method('delete')->with('field_bundle_settings_node__page');
		$calls = [];
		$this->wire(
			['field_config' => $configs],
			[
				'state' => $state,
				'module_handler' => $this->recordingHandler($calls),
			],
		);

		field_attach_delete_bundle('node', 'page');

		$this->assertSame(
			[
				[
					'field_attach_delete_bundle',
					[
						'node',
						'page',
						[['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'body']],
					],
				],
			],
			$calls,
		);
	}

	public function testFieldAttachFormValidateSetsTheFieldErrorsOnTheFormState(): void
	{
		$entity = $this->entityWithViolation();
		$display = $this->createMock(EntityFormDisplayInterface::class);
		$display->expects($this->once())->method('extractFormValues');
		$this->wire(
			[],
			[
				'entity_display.repository' => $this->formDisplayFor('page', $display),
				'module_handler' => $this->moduleHandler(),
			],
		);
		$state = $this->createMock(FormStateInterface::class);
		$state
			->expects($this->once())
			->method('setErrorByName')
			->with('title', 'Title is required.');

		field_attach_form_validate('node', $entity, [], $state);
	}

	public function testFieldAttachSubmitCopiesTheSubmittedValuesOntoTheEntity(): void
	{
		$entity = $this->contentEntity('en');
		$entity->method('bundle')->willReturn('page');
		$seen = [];
		$display = $this->createMock(EntityFormDisplayInterface::class);
		$display
			->method('extractFormValues')
			->willReturnCallback(static function (ContentEntityInterface $target, array $form) use (
				&$seen,
				$entity,
			): void {
				$seen = [$target === $entity, $form];
			});
		$calls = [];
		$this->wire(
			[],
			[
				'entity_display.repository' => $this->formDisplayFor('page', $display),
				'module_handler' => $this->recordingHandler($calls),
			],
		);
		$form = ['title' => ['#value' => 'Hi']];

		$state = $this->createMock(FormStateInterface::class);

		field_attach_submit('node', $entity, $form, $state);

		$this->assertSame([true, $form], $seen);
		$this->assertSame([], $calls);
	}

	public function testFieldAttachValidateThrowsTheErrorsByFieldAndLanguage(): void
	{
		$entity = $this->entityWithViolation();
		$this->wire([], ['module_handler' => $this->moduleHandler()]);

		try {
			field_attach_validate('node', $entity);
			$this->fail('No exception was thrown.');
		} catch (FieldValidationException $exception) {
			$errors = $exception->errors;
			$this->assertSame('Title is required.', $errors['title']['en'][0][0]['message']);
		}
	}

	public function testFieldAttachValidateAcceptsAnEntityWithoutViolations(): void
	{
		$entity = $this->contentEntity('en');
		$entity->method('validate')->willReturn(new EntityConstraintViolationList($entity, []));
		$this->wire([], ['module_handler' => $this->moduleHandler()]);

		$this->expectNotToPerformAssertions();
		field_attach_validate('node', $entity);
	}

	public function testFieldAttachPresaveRunsEachItemListThenTheHooks(): void
	{
		$items = $this->createMock(FieldItemListInterface::class);
		$items->expects($this->once())->method('preSave');
		$entity = $this->createMock(FieldableEntityInterface::class);
		$entity->method('getFields')->willReturn(['body' => $items]);
		$calls = [];
		$this->wire([], ['module_handler' => $this->recordingHandler($calls)]);

		field_attach_presave('node', $entity);

		$this->assertSame([['field_attach_presave', ['node', $entity]]], $calls);
	}

	public function testFieldAttachUpdateSavesOnceAndStopsReentry(): void
	{
		$saves = 0;
		$entity = $this->createMock(ContentEntityInterface::class);
		$entity
			->method('save')
			->willReturnCallback(static function () use (&$saves, &$entity): int {
				$saves++;
				field_attach_update('node', $entity);
				return SAVED_UPDATED;
			});
		$calls = [];
		$this->wire([], ['module_handler' => $this->recordingHandler($calls)]);

		field_attach_update('node', $entity);

		$this->assertSame(1, $saves);
		$this->assertSame(['field_attach_update', 'field_attach_update'], array_column($calls, 0));
	}

	public function testFieldFilterItemsDropsEmptyItemsAndRenumbers(): void
	{
		$items = [['value' => null], ['value' => 'kept'], ['value' => ''], ['value' => 0]];
		$kept = _field_filter_items(['module' => 'anachron_tail_no_such_module'], $items);
		$this->assertSame([['value' => 'kept'], ['value' => 0]], $kept);
	}

	public function testFieldInfoStorageTypesHoldsTheSqlStorage(): void
	{
		$this->useServices([]);
		$this->assertSame(['field_sql_storage'], array_keys(field_info_storage_types()));
		$this->assertSame(
			'field_sql_storage',
			field_info_storage_types('field_sql_storage')['module'],
		);
		$this->assertNull(field_info_storage_types('field_no_such_storage'));
	}

	public function testFieldInfoExtraFieldsReadsTheContextOfTheBundle(): void
	{
		$manager = $this->createMock(EntityFieldManagerInterface::class);
		$manager
			->method('getExtraFields')
			->with('node', 'article')
			->willReturn([
				'display' => ['links' => ['label' => 'Links', 'weight' => 1]],
				'form' => [],
			]);
		$this->useServices(['entity_field.manager' => $manager]);

		$this->assertSame(
			['links' => ['label' => 'Links', 'weight' => 1]],
			field_info_extra_fields('node', 'article', 'display'),
		);
		$this->assertSame([], field_info_extra_fields('node', 'article', 'form'));
		$this->assertSame([], field_info_extra_fields('node', 'article', 'other'));
	}

	public function testFieldExtraFieldsGetDisplayReadsTheComponentWeights(): void
	{
		$display = $this->createMock(EntityViewDisplayInterface::class);
		$display
			->method('getComponent')
			->willReturnCallback(
				static fn(string $name): ?array => $name === 'links' ? ['weight' => 4] : null,
			);
		$repository = $this->createMock(EntityDisplayRepositoryInterface::class);
		$repository
			->method('getViewDisplay')
			->with('node', 'article', 'full')
			->willReturn($display);
		$manager = $this->createMock(EntityFieldManagerInterface::class);
		$manager->method('getExtraFields')->willReturn([
			'display' => ['links' => ['label' => 'Links'], 'share' => ['label' => 'Share']],
		]);
		$this->useServices([
			'entity_field.manager' => $manager,
			'entity_display.repository' => $repository,
			'module_handler' => $this->createMock(ModuleHandlerInterface::class),
			'theme.manager' => $this->createMock(ThemeManagerInterface::class),
		]);

		$this->assertSame(
			[
				'links' => ['weight' => 4, 'visible' => true],
				'share' => ['weight' => 0, 'visible' => false],
			],
			field_extra_fields_get_display('node', 'article', 'full'),
		);
	}

	public function testFieldViewValueRendersTheItemAsTheOnlyValue(): void
	{
		$item = ['value' => 'hello'];
		$items = $this->createMock(FieldItemListInterface::class);
		$items
			->expects($this->once())
			->method('setValue')
			->with([$item]);
		$entity = $this->createMock(ContentEntityInterface::class);
		$entity->method('get')->with('body')->willReturn($items);
		$builder = $this->createMock(EntityViewBuilder::class);
		$builder
			->expects($this->once())
			->method('viewField')
			->with($items, ['type' => 'text_default'])
			->willReturn([0 => ['#markup' => 'hello']]);
		$this->useServices(['entity_type.manager' => $this->entityTypes([], ['node' => $builder])]);

		$this->assertSame(
			['#markup' => 'hello'],
			field_view_value('node', $entity, 'body', $item, ['type' => 'text_default']),
		);
	}

	public function testFieldAttachDeleteRevisionDeletesAPastRevision(): void
	{
		$revision = $this->createMock(RevisionableInterface::class);
		$revision->method('getRevisionId')->willReturn(5);
		$revision->method('isDefaultRevision')->willReturn(false);
		$storage = $this->createMock(RevisionableStorageInterface::class);
		$storage->expects($this->once())->method('deleteRevision')->with(5);
		$this->useServices(['entity_type.manager' => $this->entityTypes(['node' => $storage])]);

		field_attach_delete_revision('node', $revision);
		$this->assertSame([], CompatibilityRecord::all());
	}

	public function testFieldAttachDeleteRevisionKeepsTheCurrentRevision(): void
	{
		$current = $this->createMock(RevisionableInterface::class);
		$current->method('getRevisionId')->willReturn(6);
		$current->method('isDefaultRevision')->willReturn(true);
		$storage = $this->createMock(RevisionableStorageInterface::class);
		$storage->expects($this->never())->method('deleteRevision');
		$this->useServices(['entity_type.manager' => $this->entityTypes(['node' => $storage])]);

		field_attach_delete_revision('node', $current);
		$this->assertContains(
			'field_attach_delete_revision()',
			array_column(CompatibilityRecord::all(), 'shim'),
		);
	}

	public function testRefusalsDoNotThrow(): void
	{
		field_attach_delete_revision('node', (object) []);
		$this->assertSame('', search_help('node/1', ''));
		$this->assertContains(
			'field_attach_delete_revision()',
			array_column(CompatibilityRecord::all(), 'shim'),
		);
	}

	public function testFieldAttachLoadRevisionCopiesTheRevisionFieldValues(): void
	{
		$definition = $this->createMock(FieldDefinitionInterface::class);
		$definition
			->method('getFieldStorageDefinition')
			->willReturn($this->createMock(FieldStorageConfigInterface::class));
		$list = $this->createMock(FieldItemListInterface::class);
		$list->method('getValue')->willReturn([['value' => 'old']]);
		$revision = $this->createMock(FieldableEntityInterface::class);
		$revision->method('getFieldDefinitions')->willReturn(['body' => $definition]);
		$revision->method('get')->with('body')->willReturn($list);
		$storage = $this->createMock(RevisionableStorageInterface::class);
		$storage->expects($this->once())->method('loadRevision')->with(3)->willReturn($revision);
		$this->useServices(['entity_type.manager' => $this->entityTypes(['node' => $storage])]);

		$entity = (object) ['vid' => 3];
		field_attach_load_revision('node', [$entity]);
		$this->assertSame([LANGUAGE_NONE => [['value' => 'old']]], $entity->body);
	}

	public function testLanguageSuggestionPicksAnAvailableSuggestion(): void
	{
		$available = ['en', 'fr'];
		$this->assertSame(['fr'], _field_language_suggestion($available, 'fr', 'body'));
		$this->assertSame(['fr'], _field_language_suggestion($available, ['body' => 'fr'], 'body'));
		$this->assertSame($available, _field_language_suggestion($available, 'de', 'body'));
		$this->assertSame($available, _field_language_suggestion($available, null, 'body'));
	}

	public function testOptionsGetOptionsAddsTheEmptyOptionFirst(): void
	{
		$this->useServices(['module_handler' => $this->createMock(ModuleHandlerInterface::class)]);

		$options = _options_get_options(
			['module' => '', 'field_name' => 'size'],
			[],
			['empty_option' => '- None -'],
			'node',
			null,
		);
		$this->assertSame(['_none' => '- None -'], $options);
	}

	public function testOptionsGetOptionsStripsTheLabelsOfTheFieldOptions(): void
	{
		$items = $this->createMockForIntersectionOfInterfaces([
			FieldItemListInterface::class,
			OptionsProviderInterface::class,
		]);
		$items->method('getPossibleOptions')->willReturn(['s' => '<b>Small</b>', 'l' => 'Large']);
		$entity = $this->createMock(FieldableEntityInterface::class);
		$entity->method('hasField')->with('size')->willReturn(true);
		$entity->method('get')->with('size')->willReturn($items);
		$this->useServices(['module_handler' => $this->createMock(ModuleHandlerInterface::class)]);

		$options = _options_get_options(
			['module' => '', 'field_name' => 'size'],
			[],
			['strip_tags' => true, 'optgroups' => true],
			'node',
			$entity,
		);
		$this->assertSame(['s' => 'Small', 'l' => 'Large'], $options);
	}

	public function testUpdate7000FieldReadFieldsIsEmptyWithoutStorage(): void
	{
		$this->services([
			'entity_type.manager' => $this->entityTypeManager('field_storage_config', []),
			'plugin.manager.field.field_type' => $this->createMock(
				\Drupal\Core\Field\FieldTypePluginManagerInterface::class,
			),
		]);
		$this->assertSame([], _update_7000_field_read_fields(['field_name' => 'field_image']));
	}

	/**
	 * @param array<string, object> $storages
	 * @param array<string, object> $services
	 * @param array<string, EntityTypeInterface> $definitions
	 */
	private function wire(
		array $storages = [],
		array $services = [],
		array $definitions = [],
	): EntityTypeManagerInterface&MockObject {
		$types = $this->createMock(EntityTypeManagerInterface::class);
		$types
			->method('getStorage')
			->willReturnCallback(
				fn(string $id): EntityStorageInterface => $storages[$id] ??
					$this->createMock(EntityStorageInterface::class),
			);
		$types
			->method('getDefinition')
			->willReturnCallback(fn(string $id) => $definitions[$id] ?? null);
		$types
			->method('hasDefinition')
			->willReturnCallback(fn(string $id) => isset($definitions[$id]));
		$types->method('getDefinitions')->willReturn($definitions);
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository
			->method('getEntityTypeFromClass')
			->willReturnCallback(fn(string $class) => self::ENTITY_TYPES[$class]);
		$services += [
			'entity_field.manager' => $this->createMock(EntityFieldManagerInterface::class),
			'entity_type.bundle.info' => $this->createMock(EntityTypeBundleInfoInterface::class),
		];
		$container = new Container();
		$container->set('entity_type.manager', $types);
		$container->set('entity_type.repository', $repository);
		foreach ($services as $id => $service) {
			$container->set($id, $service);
		}
		\Drupal::setContainer($container);
		return $types;
	}

	private function fieldStorage(
		string $name = 'field_x',
		string $module = 'text',
	): FieldStorageConfigInterface {
		$storage = $this->createMock(FieldStorageConfigInterface::class);
		$storage->method('getName')->willReturn($name);
		$storage->method('getType')->willReturn('text');
		$storage->method('getTypeProvider')->willReturn($module);
		$storage->method('getSettings')->willReturn([]);
		$storage->method('getCardinality')->willReturn(1);
		$storage->method('isTranslatable')->willReturn(false);
		$storage->method('isLocked')->willReturn(false);
		$storage->method('getIndexes')->willReturn([]);
		$storage->method('getColumns')->willReturn([]);
		$storage->method('getBundles')->willReturn(['page']);
		$storage->method('getTargetEntityTypeId')->willReturn('node');
		$storage->method('id')->willReturn("node.$name");
		return $storage;
	}

	private function contentEntity(string $langcode = 'en'): ContentEntityInterface&MockObject
	{
		$language = $this->createMock(LanguageInterface::class);
		$language->method('getId')->willReturn($langcode);
		$entity = $this->createMock(ContentEntityInterface::class);
		$entity->method('language')->willReturn($language);
		$entity->method('hasTranslation')->willReturn(false);
		return $entity;
	}

	/**
	 * @param array<string, mixed> $third_party
	 */
	private function fieldConfig(
		string $bundle,
		string $name,
		string $label,
		array $third_party = [],
	): FieldConfig&MockObject {
		$config = $this->createMock(FieldConfig::class);
		$config->method('id')->willReturn("node.$bundle.$name");
		$config->method('getName')->willReturn($name);
		$config->method('getTargetEntityTypeId')->willReturn('node');
		$config->method('getTargetBundle')->willReturn($bundle);
		$config->method('getLabel')->willReturn($label);
		$config->method('getDescription')->willReturn('');
		$config->method('isRequired')->willReturn(false);
		$config->method('getSettings')->willReturn([]);
		$config->method('getDefaultValueLiteral')->willReturn([]);
		$config->method('getThirdPartySettings')->willReturn($third_party);
		return $config;
	}

	/**
	 * @param array<string, FieldConfig> $configs
	 */
	private function wireInstances(array $configs): void
	{
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->willReturnCallback(fn(string $id) => $configs[$id] ?? null);
		$storage->method('loadMultiple')->willReturn($configs);
		$form = $this->createMock(EntityDisplayInterface::class);
		$form->method('getComponent')->willReturn(null);
		$view = $this->createMock(EntityDisplayInterface::class);
		$view->method('getComponent')->willReturn(null);
		$repository = $this->createMock(EntityDisplayRepositoryInterface::class);
		$repository->method('getFormDisplay')->willReturn($form);
		$repository->method('getViewDisplay')->willReturn($view);
		$repository->method('getViewModeOptionsByBundle')->willReturn([]);
		$this->wire(
			['field_config' => $storage],
			['entity_display.repository' => $repository, 'state' => $this->memoryState()],
		);
	}

	private function memoryState(): StateInterface&MockObject
	{
		$values = [];
		$state = $this->createMock(StateInterface::class);
		$state
			->method('get')
			->willReturnCallback(function (string $key, mixed $default = null) use (
				&$values,
			): mixed {
				return $values[$key] ?? $default;
			});
		$state
			->method('set')
			->willReturnCallback(function (string $key, mixed $value) use (&$values): void {
				$values[$key] = $value;
			});
		return $state;
	}

	private function moduleHandler(): ModuleHandlerInterface
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->method('invokeAll')->willReturn([]);
		return $handler;
	}

	/**
	 * @param list<array{string, array<mixed>}> $calls
	 */
	private function recordingHandler(array &$calls): ModuleHandlerInterface&MockObject
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler
			->method('invokeAll')
			->willReturnCallback(static function (string $hook, array $args) use (&$calls): array {
				$calls[] = [$hook, array_values($args)];
				return [];
			});
		return $handler;
	}

	private function instanceConfig(string $name, string $bundle = 'page'): FieldConfig&MockObject
	{
		$config = $this->createMock(FieldConfig::class);
		$config->method('getName')->willReturn($name);
		$config->method('getTargetEntityTypeId')->willReturn('node');
		$config->method('getTargetBundle')->willReturn($bundle);
		$config->method('id')->willReturn("node.$bundle.$name");
		return $config;
	}

	private function fieldValues(array $values): FieldItemListInterface&MockObject
	{
		$list = $this->createMock(FieldItemListInterface::class);
		$list->method('getValue')->willReturn($values);
		return $list;
	}

	private function languages(string $code = 'en'): LanguageManagerInterface&MockObject
	{
		$language = $this->createMock(LanguageInterface::class);
		$language->method('getId')->willReturn($code);
		$manager = $this->createMock(LanguageManagerInterface::class);
		$manager->method('getLanguages')->willReturn([$code => $language]);
		$manager->method('getDefaultLanguage')->willReturn($language);
		$manager->method('getCurrentLanguage')->willReturn($language);
		return $manager;
	}

	private function formDisplayFor(
		string $bundle,
		EntityFormDisplayInterface $display,
	): EntityDisplayRepositoryInterface&MockObject {
		$repository = $this->createMock(EntityDisplayRepositoryInterface::class);
		$repository->method('getFormDisplay')->with('node', $bundle)->willReturn($display);
		return $repository;
	}

	private function entityWithViolation(): ContentEntityInterface&MockObject
	{
		$violation = $this->createMock(ConstraintViolationInterface::class);
		$violation->method('getPropertyPath')->willReturn('title.0');
		$violation->method('getCode')->willReturn('required');
		$violation->method('getMessage')->willReturn('Title is required.');
		$entity = $this->contentEntity('en');
		$entity->method('bundle')->willReturn('page');
		$entity->method('hasField')->willReturn(true);
		$entity
			->method('validate')
			->willReturn(new EntityConstraintViolationList($entity, [$violation]));
		return $entity;
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$services['string_translation'] ??= $this->translation();
		$container = $this->createMock(ContainerInterface::class);
		$container
			->method('has')
			->willReturnCallback(static fn(string $id): bool => array_key_exists($id, $services));
		$container
			->method('get')
			->willReturnCallback(static fn(string $id): object => $services[$id]);
		\Drupal::setContainer($container);
	}

	private function translation(): TranslationInterface
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translateString')
			->willReturnCallback(
				static fn(TranslatableMarkup $markup): string => $markup->getUntranslatedString(),
			);
		return $translation;
	}

	/**
	 * @param array<string, object> $storages
	 * @param array<string, object> $builders
	 */
	private function entityTypes(
		array $storages = [],
		array $builders = [],
	): EntityTypeManagerInterface {
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager
			->method('getStorage')
			->willReturnCallback(static fn(string $type): object => $storages[$type]);
		$manager
			->method('getViewBuilder')
			->willReturnCallback(static fn(string $type): object => $builders[$type]);
		return $manager;
	}

	/**
	 * @param array<string, object> $services
	 */
	private function services(array $services): void
	{
		$services['string_translation'] ??= $this->translationTailFile();
		$services['entity_type.repository'] ??= $this->entityTypeRepository();
		$container = $this->createMock(ContainerInterface::class);
		$container
			->method('has')
			->willReturnCallback(static fn(string $id): bool => isset($services[$id]));
		$container
			->method('get')
			->willReturnCallback(
				static fn(string $id): object => $services[$id] ??
					throw new \LogicException('No service ' . $id),
			);
		\Drupal::setContainer($container);
	}

	private function entityTypeRepository(): EntityTypeRepositoryInterface
	{
		$types = [
			'Drupal\image\Entity\ImageStyle' => 'image_style',
			'Drupal\field\Entity\FieldStorageConfig' => 'field_storage_config',
			'Drupflare\Anachron\Drupal\Entity\Role' => 'user_role',
			'Drupal\file\Entity\File' => 'file',
		];
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository
			->method('getEntityTypeFromClass')
			->willReturnCallback(static fn(string $class): string => $types[$class] ?? 'node');
		return $repository;
	}

	private function translationTailFile(): TranslationInterface
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translate')
			->willReturnCallback(
				static fn(string $string, array $args = [], array $options = []): string => strtr(
					$string,
					$args,
				),
			);
		return $translation;
	}

	/**
	 * @param array<string, object> $entities
	 */
	private function entityTypeManager(string $type, array $entities): object
	{
		$storage = $this->createMock(\Drupal\Core\Entity\EntityStorageInterface::class);
		$storage
			->method('load')
			->willReturnCallback(static fn($id): ?object => $entities[$id] ?? null);
		$storage->method('loadMultiple')->willReturn([]);
		$manager = $this->createMock(\Drupal\Core\Entity\EntityTypeManagerInterface::class);
		$manager->method('getStorage')->with($type)->willReturn($storage);
		return $manager;
	}

	public function testLegacyFieldInstanceWritesChangeTheCopyNotTheEntity(): void
	{
		$config = $this->fieldConfig('page', 'body', 'Old label', ['custom' => 'stored']);
		$this->wireInstances(['node.page.body' => $config]);

		$instance = field_info_instance('node', 'body', 'page');
		$instance['label'] = 'New label';
		$instance['widget']['weight'] = 7;
		unset($instance['description']);

		self::assertSame('New label', $instance['label']);
		self::assertSame(7, $instance->toArray()['widget']['weight']);
		self::assertFalse(isset($instance['description']));
		self::assertSame('stored', $instance['custom']);
	}

	public function testFieldReadInstancesMatchesStableIdsAndTheDeletedFlag(): void
	{
		$body = $this->fieldConfig('page', 'body', 'Body');
		$tags = $this->fieldConfig('article', 'tags', 'Tags');
		$this->wireInstances(['node.page.body' => $body, 'node.article.tags' => $tags]);
		CompatibilityRecord::reset();

		$id = field_info_instance('node', 'body', 'page')['id'];
		self::assertIsInt($id);
		$matches = field_read_instances(['id' => $id]);
		self::assertCount(1, $matches);
		self::assertSame('body', $matches[0]['field_name']);
		self::assertSame(
			'body',
			field_read_instances(['field_id' => $matches[0]['field_id']])[0]['field_name'],
		);
		self::assertCount(2, field_read_instances(['deleted' => false]));
		self::assertCount(2, field_read_instances(['entity_type' => ['node', 'user']]));
		self::assertSame([], field_read_instances(['deleted' => true]));
		self::assertStringContainsString(
			'deleted instances',
			array_column(CompatibilityRecord::all(), 'detail', 'shim')['field_read_instances()'],
		);
		self::assertSame([], field_read_instances(['data' => 'a:0:{}']));
		self::assertStringContainsString(
			'data',
			array_column(CompatibilityRecord::all(), 'detail', 'shim')['field_read_instances()'],
		);
	}

	public function testFieldAttachPrepareViewSkipsAnEntityPreparedBefore(): void
	{
		$entity = $this->contentEntity('en');
		anachron_d7_prepare_state($entity, 'field_view', true);
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->expects($this->never())->method('invokeAll');
		$this->wire([], ['module_handler' => $handler]);

		field_attach_prepare_view('node', [1 => $entity], 'teaser', 'en');
	}

	public function testFieldCreateFieldInvokesTheCreateHookWithTheStorage(): void
	{
		$storages = $this->createMock(EntityStorageInterface::class);
		$storages->method('create')->willReturn($this->fieldStorage('field_x', 'text'));
		$types = $this->createMock(FieldTypePluginManagerInterface::class);
		$types->method('getDefinitions')->willReturn([]);
		$calls = [];
		$this->wire(
			['field_storage_config' => $storages],
			[
				'module_handler' => $this->recordingHandler($calls),
				'plugin.manager.field.field_type' => $types,
			],
		);

		field_create_field(['field_name' => 'field_x', 'type' => 'text']);

		self::assertSame('field_create_field', $calls[0][0]);
		self::assertSame('field_x', $calls[0][1][0]['field_name']);
	}

	public function testFieldCreateInstanceInvokesTheCreateInstanceHookAfterTheSave(): void
	{
		$config = $this->createMock(FieldConfig::class);
		$config->expects($this->once())->method('save');
		$configs = $this->createMock(EntityStorageInterface::class);
		$configs->method('create')->willReturn($config);
		$storages = $this->createMock(EntityStorageInterface::class);
		$storages->method('load')->willReturn($this->fieldStorage());
		$calls = [];
		$this->wire(
			['field_config' => $configs, 'field_storage_config' => $storages],
			['module_handler' => $this->recordingHandler($calls)],
			['node' => $this->createStub(EntityTypeInterface::class)],
		);

		field_create_instance([
			'field_name' => 'field_x',
			'entity_type' => 'node',
			'bundle' => 'page',
		]);

		self::assertSame('field_create_instance', $calls[0][0]);
		self::assertSame($config, $calls[0][1][0]->entity());
	}
}

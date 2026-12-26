<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

// the unit bootstrap maps only some core modules; the file entity interface is needed here
spl_autoload_register(static function (string $class): void {
	$prefix = 'Drupal\\file\\';
	if (!str_starts_with($class, $prefix)) {
		return;
	}
	$relative = str_replace('\\', '/', substr($class, strlen($prefix)));
	$path = dirname(__DIR__, 5) . "/vendor/drupal/core/modules/file/src/$relative.php";
	if (is_file($path)) {
		require $path;
	}
});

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

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Merge;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Image\ImageInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\image\Entity\ImageStyle;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

final class ImageModuleTest extends TestCase
{
	/**
	 * @var string[]
	 */
	private array $paths = [];

	private string $tempRoot = '';

	protected function tearDown(): void
	{
		foreach (array_reverse($this->paths) as $path) {
			is_dir($path) ? rmdir($path) : @unlink($path);
		}

		if ($this->tempRoot !== '') {
			@unlink($this->tempRoot . '/config/install/image.style.anachron_tail.yml');
			@rmdir($this->tempRoot . '/config/install');
			@rmdir($this->tempRoot . '/config');
			@rmdir($this->tempRoot);
		}
	}

	public function testEffectApplyRunsTheNamedCallback(): void
	{
		$resource = $this->imageResource();
		$resource->expects($this->once())->method('desaturate')->willReturn(true);

		$this->assertTrue(
			image_effect_apply($this->imageObject(200, 100, $resource), [
				'effect callback' => 'image_desaturate_effect',
				'data' => [],
			]),
		);
		$this->assertFalse(
			image_effect_apply($this->imageObject(200, 100, $resource), [
				'effect callback' => 'image_no_such_effect',
				'data' => [],
			]),
		);
	}

	public function testCropEffectAnchorsToTheRightAndBottom(): void
	{
		$resource = $this->imageResource();
		$resource->expects($this->once())->method('crop')->with(150, 50, 50, 50)->willReturn(true);
		$image = $this->imageObject(200, 100, $resource);

		$this->assertTrue(
			image_crop_effect($image, ['anchor' => 'right-bottom', 'width' => 50, 'height' => 50]),
		);
	}

	public function testResizeAndScaleDimensionsFollowTheirEffects(): void
	{
		$dimensions = ['width' => 200, 'height' => 100];
		image_resize_dimensions($dimensions, ['width' => 30, 'height' => 40]);
		$this->assertSame(['width' => 30, 'height' => 40], $dimensions);

		$dimensions = ['width' => 200, 'height' => 100];
		image_scale_dimensions($dimensions, ['width' => 100, 'height' => null, 'upscale' => false]);
		$this->assertSame(['width' => 100, 'height' => 50], $dimensions);
	}

	public function testRotateDimensionsSwapsForAQuarterTurn(): void
	{
		$dimensions = ['width' => 200, 'height' => 100];

		image_rotate_dimensions($dimensions, ['degrees' => 90, 'random' => false]);

		$this->assertSame(['width' => 100, 'height' => 200], $dimensions);
	}

	public function testImageDefaultStyleRevertReturnsTrueWithoutAModuleDefault(): void
	{
		$this->services([
			'stream_wrapper_manager' => $this->streamWrappers([]),
			'module_handler' => $this->moduleHandlerReturningEmpty(),
			'extension.list.module' => $this->moduleList([]),
			'app.root' => '/nonexistent-root',
			'entity_type.manager' => $this->entityTypeManager('image_style', []),
		]);
		$this->assertTrue(image_default_style_revert(['name' => 'anachron_tail']));
	}

	public function testImageDefaultStyleRevertRestoresTheModuleConfig(): void
	{
		$this->tempRoot = sys_get_temp_dir() . '/anachron-tail4-' . getmypid();
		mkdir($this->tempRoot . '/config/install', 0777, true);
		file_put_contents(
			$this->tempRoot . '/config/install/image.style.anachron_tail.yml',
			"name: anachron_tail\nlabel: 'Tail'\neffects: {}\n",
		);
		$config = $this->createMock(\Drupal\Core\Config\Config::class);
		$config
			->expects($this->once())
			->method('setData')
			->with([
				'name' => 'anachron_tail',
				'label' => 'Tail',
				'effects' => [],
			])
			->willReturnSelf();
		$config->expects($this->once())->method('save')->willReturnSelf();
		$factory = $this->createMock(\Drupal\Core\Config\ConfigFactoryInterface::class);
		$factory->method('getEditable')->with('image.style.anachron_tail')->willReturn($config);
		$module = $this->createMock(\Drupal\Core\Extension\Extension::class);
		$module->method('getPath')->willReturn($this->tempRoot);
		$this->services([
			'stream_wrapper_manager' => $this->streamWrappers([]),
			'module_handler' => $this->moduleHandlerReturningEmpty(),
			'extension.list.module' => $this->moduleList(['anachron_tail' => $module]),
			'app.root' => '',
			'config.factory' => $factory,
		]);
		$this->assertTrue(image_default_style_revert(['name' => 'anachron_tail']));
	}

	public function testImageEffectDeleteWithNoMatchingStyleDoesNothing(): void
	{
		$this->services([
			'entity_type.manager' => $this->entityTypeManager('image_style', []),
		]);
		image_effect_delete(['ieid' => 1, 'isid' => 2]);
		$this->assertTrue(true);
	}

	public function testImageStyleFlushInvokesHooksWithTheStyle(): void
	{
		$style = ['name' => 'thumbnail', 'effects' => []];
		$moduleHandler = $this->createMock(\Drupal\Core\Extension\ModuleHandlerInterface::class);
		$moduleHandler
			->expects($this->once())
			->method('invokeAll')
			->with('image_style_flush', [$style])
			->willReturn([]);
		$this->services([
			'stream_wrapper_manager' => $this->streamWrappers([]),
			'module_handler' => $moduleHandler,
		]);
		image_style_flush($style);
	}

	public function testImageStyleCreateDerivativeFailsWithoutASource(): void
	{
		$toolkits = $this->createMock(\Drupal\Core\ImageToolkit\ImageToolkitManager::class);
		$toolkits->method('getDefaultToolkitId')->willReturn(null);
		$this->services(['image.toolkit.manager' => $toolkits]);
		$this->assertFalse(
			image_style_create_derivative(
				['effects' => []],
				'/nonexistent/source.png',
				'public://x.png',
			),
		);
	}

	public function testImageStylePathBuildsDerivativeUri(): void
	{
		$streams = (new \ReflectionClass(
			\Drupal\Core\StreamWrapper\StreamWrapperManager::class,
		))->newInstanceWithoutConstructor();
		$this->services([
			'stream_wrapper_manager' => $streams,
			'config.factory' => $this->configFactory('system.file', ['default_scheme' => 'public']),
		]);
		$this->assertSame(
			'public://styles/thumbnail/public/photo.jpg',
			image_style_path('thumbnail', 'photo.jpg'),
		);
		$this->assertSame(
			'private://styles/thumbnail/private/a/b.jpg',
			image_style_path('thumbnail', 'private://a/b.jpg'),
		);
	}

	public function testImageResizeFormRequiresBothDimensions(): void
	{
		$this->services([]);
		$form = image_resize_form(['width' => 40]);
		$this->assertSame(40, $form['width']['#default_value']);
		$this->assertSame('', $form['height']['#default_value']);
		$this->assertTrue($form['width']['#required']);
		$this->assertSame(
			['_anachron_d7_image_effect_integer_validate'],
			$form['height']['#element_validate'],
		);
	}

	public function testImageScaleFormMakesDimensionsOptional(): void
	{
		$this->services([]);
		$form = image_scale_form(['upscale' => 1]);
		$this->assertFalse($form['width']['#required']);
		$this->assertFalse($form['height']['#required']);
		$this->assertSame(['_anachron_d7_image_effect_scale_validate'], $form['#element_validate']);
		$this->assertSame(1, $form['upscale']['#default_value']);
	}

	public function testImageFieldInstanceSettingsFormBuildsResolutionFields(): void
	{
		$this->services([]);
		$form = image_field_instance_settings_form(
			['settings' => ['uri_scheme' => 'public']],
			[
				'settings' => [
					'max_resolution' => '640x480',
					'min_resolution' => '',
					'alt_field' => 1,
					'title_field' => 0,
					'default_image' => 0,
				],
			],
		);
		$this->assertSame('640', $form['max_resolution']['x']['#default_value']);
		$this->assertSame('480', $form['max_resolution']['y']['#default_value']);
		$this->assertSame('', $form['min_resolution']['x']['#default_value']);
		$this->assertSame('public://default_images/', $form['default_image']['#upload_location']);
	}

	public function testImageFieldLoadEmptiesItemsWhoseFileIsMissing(): void
	{
		$this->services([
			'entity_type.manager' => $this->entityTypeManager('file', []),
		]);
		$entity = $this->createMock(EntityInterface::class);
		$items = [7 => [['fid' => 9]]];
		image_field_load('node', [7 => $entity], [], [], 'und', $items, null);
		$this->assertSame([7 => [null]], $items);
	}

	public function testImageFieldPresaveDropsItemsWithoutAFile(): void
	{
		$this->services([
			'entity_type.manager' => $this->entityTypeManager('file', []),
		]);
		$entity = $this->createMock(EntityInterface::class);
		$items = [['fid' => 0], ['fid' => 9]];
		image_field_presave('node', $entity, [], [], 'und', $items);
		$this->assertSame([], $items);
	}

	public function testImageFieldInsertAddsOneUsagePerFile(): void
	{
		$merge = $this->createMock(Merge::class);
		$merge->method('keys')->willReturnSelf();
		$merge->method('fields')->willReturnSelf();
		$merge->method('expression')->willReturnSelf();
		$merge->expects($this->once())->method('execute');
		$database = $this->createMock(Connection::class);
		$database->expects($this->once())->method('merge')->with('file_usage')->willReturn($merge);
		$this->services(['database' => $database]);
		$entity = $this->createMock(EntityInterface::class);
		$entity->method('id')->willReturn(5);
		$entity->method('bundle')->willReturn('article');
		$items = [['fid' => 3]];
		image_field_insert('node', $entity, [], [], 'und', $items);
	}

	public function testImageFieldUpdateSkipsEntitiesWithoutTheField(): void
	{
		$database = $this->createMock(Connection::class);
		$database->expects($this->never())->method('merge');
		$this->services(['database' => $database]);
		$entity = $this->createMock(EntityInterface::class);
		$items = [['fid' => 3]];
		image_field_update('node', $entity, ['field_name' => 'field_image'], [], 'und', $items);
	}

	public function testImageFieldDeleteWithNoItemsTouchesNoUsage(): void
	{
		$database = $this->createMock(Connection::class);
		$database->expects($this->never())->method('merge');
		$this->services(['database' => $database]);
		$entity = $this->createMock(EntityInterface::class);
		$entity->method('id')->willReturn(5);
		$entity->method('bundle')->willReturn('article');
		$items = [];
		image_field_delete('node', $entity, [], [], 'und', $items);
		image_field_delete_revision('node', $entity, [], [], 'und', $items);
		$this->assertSame([], $items);
	}

	public function testImageStyleUrlKeepsTheTokenWhenTheSuppressVariableIsUnset(): void
	{
		$this->styleUrlServices([], [], 'https://example.test/styles/thumb/a.jpg?itok=abc&w=10');

		$this->assertSame(
			'https://example.test/styles/thumb/a.jpg?itok=abc&w=10',
			image_style_url('thumb', 'public://a.jpg'),
		);
	}

	public function testImageStyleUrlDropsItokWhenTheSuppressVariableIsTrue(): void
	{
		$this->styleUrlServices(
			['image_suppress_itok_output' => true],
			[],
			'https://example.test/styles/thumb/a.jpg?w=10&itok=abc&h=5',
		);

		$this->assertSame(
			'https://example.test/styles/thumb/a.jpg?w=10&h=5',
			image_style_url('thumb', 'public://a.jpg'),
		);
	}

	public function testImageStyleUrlHasNoQueryWhenItokWasTheOnlyKey(): void
	{
		$this->styleUrlServices(
			['image_suppress_itok_output' => true],
			[],
			'https://example.test/styles/thumb/a.jpg?itok=abc',
		);

		$this->assertSame(
			'https://example.test/styles/thumb/a.jpg',
			image_style_url('thumb', 'public://a.jpg'),
		);
	}

	public function testImageStyleUrlKeepsTheTokenWhenTheSuppressVariableIsFalse(): void
	{
		$this->styleUrlServices(
			['image_suppress_itok_output' => false],
			[],
			'https://example.test/styles/thumb/a.jpg?itok=abc',
		);

		$this->assertSame(
			'https://example.test/styles/thumb/a.jpg?itok=abc',
			image_style_url('thumb', 'public://a.jpg'),
		);
	}

	public function testImageStyleUrlNotesAnInsecureMismatchOncePerRequest(): void
	{
		CompatibilityRecord::reset();
		$this->styleUrlServices(
			['image_allow_insecure_derivatives' => true],
			['allow_insecure_derivatives' => false],
			'https://example.test/styles/thumb/a.jpg?itok=abc',
		);

		image_style_url('thumb', 'public://a.jpg');
		image_style_url('thumb', 'public://a.jpg');

		$entries = array_values(
			array_filter(
				CompatibilityRecord::all(),
				static fn(array $entry): bool => $entry['shim'] === 'image_style_url()',
			),
		);
		$this->assertCount(1, $entries);
		$this->assertSame(CompatibilityRecord::CHANGED, $entries[0]['outcome']);
	}

	public function testImageStyleUrlDoesNotNoteAnInsecureVariableThatMatchesConfig(): void
	{
		CompatibilityRecord::reset();
		$this->styleUrlServices(
			['image_allow_insecure_derivatives' => true],
			['allow_insecure_derivatives' => true],
			'https://example.test/styles/thumb/a.jpg?itok=abc',
		);

		image_style_url('thumb', 'public://a.jpg');

		$this->assertSame([], CompatibilityRecord::all());
	}

	/**
	 * @param array<string, mixed> $state
	 * @param array<string, mixed> $imageSettings
	 */
	private function styleUrlServices(array $state, array $imageSettings, string $buildUrl): void
	{
		$style = $this->createMock(ImageStyle::class);
		$style->method('buildUrl')->willReturn($buildUrl);
		$stateService = $this->createMock(StateInterface::class);
		$stateService
			->method('get')
			->willReturnCallback(
				static fn(string $key, mixed $default = null): mixed => $state[$key] ?? $default,
			);
		$wrappers = $this->createMock(StreamWrapperManagerInterface::class);
		$wrappers->method('isValidScheme')->willReturn(true);
		$this->services([
			'state' => $stateService,
			'stream_wrapper_manager' => $wrappers,
			'config.factory' => $this->configFactory('image.settings', $imageSettings),
			'entity_type.manager' => $this->entityTypeManager('image_style', ['thumb' => $style]),
		]);
	}

	private function imageObject(int $width, int $height, ImageInterface $resource): object
	{
		return (object) [
			'source' => 'image.png',
			'toolkit' => 'gd',
			'info' => ['width' => $width, 'height' => $height, 'mime_type' => 'image/png'],
			'resource' => $resource,
		];
	}

	private function imageResource(): ImageInterface&MockObject
	{
		$resource = $this->createMock(ImageInterface::class);
		$resource->method('getWidth')->willReturn(1);
		$resource->method('getHeight')->willReturn(1);
		return $resource;
	}

	public function testImageFieldWidgetProcessRecordsARefusalAndReturnsTheElement(): void
	{
		CompatibilityRecord::reset();
		$form_state = [];
		$element = ['#type' => 'image_image'];
		$this->assertSame($element, image_field_widget_process($element, $form_state, []));
		$entries = CompatibilityRecord::all();
		$this->assertSame('image_field_widget_process()', $entries[0]['shim']);
		$this->assertSame(CompatibilityRecord::REFUSED, $entries[0]['outcome']);
	}

	public function testImageEffectDefinitionLoadReturnsFalseAndRecordsARefusal(): void
	{
		CompatibilityRecord::reset();
		$this->assertFalse(image_effect_definition_load('image_scale'));
		$entries = CompatibilityRecord::all();
		$this->assertSame('image_effect_definition_load()', $entries[0]['shim']);
		$this->assertSame(CompatibilityRecord::REFUSED, $entries[0]['outcome']);
	}

	public function testImageStyleTransformDimensionsLeavesDimensionsAloneForAnUnknownStyle(): void
	{
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->willReturn(null);
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('getStorage')->willReturn($storage);
		$this->services(['entity_type.manager' => $manager]);
		$dimensions = ['width' => 10, 'height' => 20];
		image_style_transform_dimensions('missing', $dimensions);
		$this->assertSame(['width' => 10, 'height' => 20], $dimensions);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function services(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
		$services['string_translation'] ??= $this->translation();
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

	private function translation(): TranslationInterface
	{
		$translation = $this->createMock(TranslationInterface::class);
		// core 11.5 types the result, so an unstubbed call may not answer null
		$translation
			->method('translateString')
			->willReturnCallback(
				static fn(
					\Drupal\Core\StringTranslation\TranslatableMarkup $markup,
				): string => $markup->getUntranslatedString(),
			);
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
	 * @param array<string, mixed> $values
	 */
	private function configFactory(string $name, array $values): object
	{
		$config = $this->createMock(\Drupal\Core\Config\ImmutableConfig::class);
		$config
			->method('get')
			->willReturnCallback(static fn(string $key): mixed => $values[$key] ?? null);
		$factory = $this->createMock(\Drupal\Core\Config\ConfigFactoryInterface::class);
		$factory->method('get')->with($name)->willReturn($config);
		return $factory;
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

	/**
	 * @param array<string, object> $modules
	 */
	private function moduleList(array $modules): object
	{
		$list = $this->createMock(\Drupal\Core\Extension\ModuleExtensionList::class);
		$list->method('getList')->willReturn($modules);
		return $list;
	}

	/**
	 * @param string[] $wrappers
	 */
	private function streamWrappers(array $wrappers): object
	{
		$manager = $this->createMock(StreamWrapperManagerInterface::class);
		$manager->method('getWrappers')->willReturn(array_fill_keys($wrappers, []));
		return $manager;
	}

	private function moduleHandlerReturningEmpty(): object
	{
		$handler = $this->createMock(\Drupal\Core\Extension\ModuleHandlerInterface::class);
		$handler->method('invokeAll')->willReturn([]);
		return $handler;
	}
}

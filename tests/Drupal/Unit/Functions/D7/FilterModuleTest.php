<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\filter\Entity\FilterFormat;
use Drupflare\Anachron\Drupal\Entity\Role;
use Drupflare\Anachron\Drupal\Entity\WrappedConfigEntity;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Config\Entity\ConfigEntityBase;

require_once __DIR__ . '/../../../../../src/Drupal/constants/bootstrap.php';
// The unit bootstrap does not map the filter module's namespace.
require_once __DIR__ .
	'/../../../../../vendor/drupal/core/modules/filter/src/FilterFormatInterface.php';
require_once __DIR__ .
	'/../../../../../vendor/drupal/core/modules/filter/src/Entity/FilterFormat.php';
// Global functions, because hooks are called by name.
require_once __DIR__ . '/fixtures/hooks.php';

final class FilterModuleTest extends TestCase
{
	protected function tearDown(): void
	{
		\Drupal::unsetContainer();
	}

	public function testFilterFormatLoadReturnsEnabledFormatOnly(): void
	{
		$enabled = $this->createMock(FilterFormat::class);
		$enabled->method('status')->willReturn(true);
		$enabled
			->method('get')
			->willReturnCallback(fn($name) => $name === 'format' ? 'basic_html' : null);
		$disabled = $this->createMock(FilterFormat::class);
		$disabled->method('status')->willReturn(false);
		$this->container([
			'entity_type.manager' => $this->entityTypeManager([
				'filter_format' => $this->storage(['basic_html' => $enabled, 'off' => $disabled]),
			]),
		]);

		$format = filter_format_load('basic_html');
		self::assertInstanceOf(WrappedConfigEntity::class, $format);
		self::assertSame('basic_html', $format->__get('format'));
		self::assertFalse(filter_format_load('off'));
		self::assertFalse(filter_format_load('missing'));
	}

	public function testFilterAccessGrantsFallbackAndChecksPermission(): void
	{
		$config = $this->createMock(ImmutableConfig::class);
		$config->method('get')->with('fallback_format')->willReturn('plain_text');
		$configFactory = $this->createMock(ConfigFactoryInterface::class);
		$configFactory->method('get')->with('filter.settings')->willReturn($config);
		$basic = $this->createMock(FilterFormat::class);
		$basic->method('getPermissionName')->willReturn('use text format basic_html');
		$this->container([
			'config.factory' => $configFactory,
			'entity_type.manager' => $this->entityTypeManager([
				'filter_format' => $this->storage(['basic_html' => $basic]),
			]),
		]);
		$format = static fn(string $id): object => (object) ['format' => $id];

		self::assertTrue(filter_access($format('plain_text'), $this->account([])));
		self::assertFalse(
			filter_access($format('missing'), $this->account(['use text format missing'])),
		);
		self::assertTrue(
			filter_access($format('basic_html'), $this->account(['use text format basic_html'])),
		);
		self::assertFalse(filter_access($format('basic_html'), $this->account([])));
	}

	public function testFilterFormatSaveMapsCoreAndLegacyFilters(): void
	{
		$format = $this->createMock(FilterFormat::class);
		$format->method('set')->willReturnSelf();
		$format->expects($this->once())->method('save');
		$configs = [];
		$format
			->expects($this->exactly(2))
			->method('setFilterConfig')
			->willReturnCallback(function (string $id, array $config) use (&$configs): void {
				$configs[$id] = $config;
			});
		$format
			->expects($this->once())
			->method('setThirdPartySetting')
			->with('anachron', 'd7_filters', [
				'my_filter' => [
					'status' => true,
					'weight' => 5,
					'settings' => [],
					'module' => 'mine',
				],
			]);
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->willReturn(null);
		$storage
			->expects($this->once())
			->method('create')
			->with(['format' => 'basic_html'])
			->willReturn($format);
		$this->container([
			'entity_type.manager' => $this->entityTypeManager([
				'filter_format' => $storage,
			]),
		]);

		$saved = filter_format_save(
			(object) [
				'format' => 'basic_html',
				'name' => ' Basic ',
				'status' => 1,
				'weight' => 0,
				'filters' => [
					'filter_html' => [
						'status' => 1,
						'weight' => 0,
						'settings' => ['allowed_html' => '<p>'],
					],
					'my_filter' => [
						'status' => 1,
						'weight' => 5,
						'settings' => [],
						'module' => 'mine',
					],
				],
			],
		);

		self::assertSame(SAVED_NEW, $saved);
		self::assertSame(
			[
				'id' => 'filter_html',
				'status' => true,
				'weight' => 0,
				'settings' => ['allowed_html' => '<p>'],
			],
			$configs['filter_html'],
		);
		self::assertSame(
			[
				'id' => 'legacy_filter',
				'status' => true,
				'weight' => 5,
				'settings' => ['d7_filter' => 'my_filter', 'd7_settings' => []],
			],
			$configs['legacy_my_filter'],
		);
	}

	public function testFilterFormatDisableSavesDisabledFormat(): void
	{
		$format = $this->createMock(ConfigEntityBase::class);
		$format->expects($this->once())->method('disable')->willReturnSelf();
		$format->expects($this->once())->method('save');
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->with('basic_html')->willReturn($format);
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('getStorage')->with('filter_format')->willReturn($storage);
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->method('invokeAll')->willReturn([]);
		$this->useServices(['entity_type.manager' => $manager, 'module_handler' => $handler]);

		filter_format_disable((object) ['format' => 'basic_html']);
	}

	public function testFilterPermissionNameSkipsFallbackFormat(): void
	{
		$config = $this->createMock(ImmutableConfig::class);
		$config->method('get')->with('fallback_format')->willReturn('plain_text');
		$factory = $this->createMock(ConfigFactoryInterface::class);
		$factory->method('get')->with('filter.settings')->willReturn($config);
		$this->useServices(['config.factory' => $factory]);

		$this->assertSame(
			'use text format basic_html',
			filter_permission_name((object) ['format' => 'basic_html']),
		);
		$this->assertFalse(filter_permission_name((object) ['format' => 'plain_text']));
	}

	public function testFilterDomSerializeReturnsBodyContent(): void
	{
		$this->assertSame('<i>x</i>', filter_dom_serialize(filter_dom_load('<i>x</i>')));
	}

	public function testHtmlCorrectorClosesOpenTags(): void
	{
		$this->assertSame('<b>bold</b>', _filter_htmlcorrector('<b>bold'));
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository->method('getEntityTypeFromClass')->willReturnCallback(
			fn(string $class) => match ($class) {
				Role::class => 'user_role',
				FilterFormat::class => 'filter_format',
				default => 'user',
			},
		);
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler->method('getModuleList')->willReturn([]);
		$services += [
			'entity_type.repository' => $repository,
			'module_handler' => $moduleHandler,
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	private function account(array $permissions, array $roles = []): AccountInterface
	{
		$account = $this->createMock(AccountInterface::class);
		$account->method('id')->willReturn(7);
		$account
			->method('hasPermission')
			->willReturnCallback(fn($p) => in_array($p, $permissions, true));
		$account->method('hasRole')->willReturnCallback(fn($r) => in_array($r, $roles, true));
		$account->method('getRoles')->willReturn($roles);
		return $account;
	}

	private function storage(array $loaded): EntityStorageInterface
	{
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->willReturnCallback(fn($id) => $loaded[$id] ?? null);
		$storage
			->method('loadMultiple')
			->willReturnCallback(
				fn(?array $ids) => $ids === null
					? $loaded
					: array_intersect_key($loaded, array_flip($ids)),
			);
		return $storage;
	}

	private function entityTypeManager(array $storages): EntityTypeManagerInterface
	{
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('hasDefinition')->willReturn(true);
		$manager->method('getStorage')->willReturnCallback(fn($type) => $storages[$type]);
		return $manager;
	}

	/**
	 * Registers the given services in a fake container.
	 *
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}
}

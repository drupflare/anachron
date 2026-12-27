<?php

namespace Drupflare\Anachron\Tests\Drupal\Unit\Routing;

use Drupal\Component\Datetime\Time;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Routing\RouteBuildEvent;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupflare\Anachron\Drupal\Controller\PageCallbackController;
use Drupflare\Anachron\Drupal\Routing\HookMenuRegistry;
use Drupflare\Anachron\Drupal\Routing\HookMenuRoutes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class HookMenuRoutesTest extends TestCase
{
	public function testMenuExample(): void
	{
		$moduleName = 'menu_example';
		require_once __DIR__ . "/../../../fixtures/retrofit/$moduleName/$moduleName.module";
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler
			->method('invokeAllWith')
			->willReturnCallback(static function (string $hook, callable $callback) use (
				$moduleName,
			): void {
				if ($hook === 'menu') {
					$callback($moduleName . '_menu', $moduleName);
				}
			});
		$hookMenuRegistry = new HookMenuRegistry($moduleHandler, new NullBackend('foo'));
		$sut = new HookMenuRoutes($moduleHandler, $hookMenuRegistry);
		$collection = new RouteCollection();
		$event = new RouteBuildEvent($collection);
		$sut->onAlterRoutes($event);
		// the tab at examples/menu_example/tabs/default is a default local task, which Drupal 7 routed
		self::assertCount(21, $collection);
		$routes = $collection->all();
		$route = array_shift($routes);
		self::assertNotFalse($route);
		self::assertEquals(
			[
				'_title' => 'Menu Example',
				'_controller' => PageCallbackController::class . '::getPage',
				'_menu_callback' => '_menu_example_basic_instructions',
				// phpcs:ignore Generic.Files.LineLength.TooLong
				'_custom_page_arguments' => [
					new TranslatableMarkup(
						'This page is displayed by the simplest (and base) menu example. Note that the title of the page is the same as the link title. You can also <a href=":link">visit a similar page with no menu link</a>. Also, note that there is a hook_menu_alter() example that has changed the path of one of the menu items.',
						[
							':link' => '/examples/menu_example/path_only',
						],
					),
				],
			],
			$route->getDefaults(),
		);
		self::assertEquals(['_access' => 'TRUE'], $route->getRequirements());
	}

	public function testARouterRebuildReadsTheHookMenuOfCodeDeliveredSinceTheLastOne(): void
	{
		require_once __DIR__ . '/fixtures/views_ui_wildcard_menu.php';
		$delivered = false;
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler
			->method('invokeAllWith')
			->willReturnCallback(static function (string $hook, callable $callback) use (
				&$delivered,
			): void {
				if ($hook === 'menu' && $delivered) {
					$callback('anachron_views_ui_menu', 'anachron_views_ui');
				}
			});
		$cache = new MemoryBackend(new Time());
		$before = new RouteCollection();
		(new HookMenuRoutes(
			$moduleHandler,
			new HookMenuRegistry($moduleHandler, $cache),
		))->onAlterRoutes(new RouteBuildEvent($before));
		self::assertCount(0, $before);

		$delivered = true;
		$after = new RouteCollection();
		(new HookMenuRoutes(
			$moduleHandler,
			new HookMenuRegistry($moduleHandler, $cache),
		))->onAlterRoutes(new RouteBuildEvent($after));

		self::assertNotCount(0, $after);
	}

	public function testAViewsUiWildcardItemAlsoRoutesTheSegmentsAfterIt(): void
	{
		require_once __DIR__ . '/fixtures/views_ui_wildcard_menu.php';
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler
			->method('invokeAllWith')
			->willReturnCallback(static function (string $hook, callable $callback): void {
				if ($hook === 'menu') {
					$callback('anachron_views_ui_menu', 'anachron_views_ui');
				}
			});
		$sut = new HookMenuRoutes(
			$moduleHandler,
			new HookMenuRegistry($moduleHandler, new NullBackend('foo')),
		);
		$collection = new RouteCollection();
		$sut->onAlterRoutes(new RouteBuildEvent($collection));

		$name =
			'anachron_views_ui.' .
			substr(hash('sha256', 'admin/structure/views/nojs/%/%views_ui_cache'), 0, 25);
		self::assertSame(
			1,
			preg_match(
				$collection
					->get("$name.trailing3")
					->compile()
					->getRegex(),
				'/admin/structure/views/nojs/config-item/d7_page/page_1/field/title',
			),
		);
		self::assertSame(
			['{anachron_trailing1}', '{anachron_trailing2}', '{anachron_trailing3}'],
			array_slice(
				$collection->get("$name.trailing3")->getDefault('_custom_page_arguments'),
				-3,
			),
		);
	}

	public function testADefaultLocalTaskIsServedWithItsParentsPage(): void
	{
		require_once __DIR__ . '/fixtures/default_task_menu.php';
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler
			->method('invokeAllWith')
			->willReturnCallback(static function (string $hook, callable $callback): void {
				if ($hook === 'menu') {
					$callback('default_task_menu_menu', 'default_task_menu');
				}
			});
		$sut = new HookMenuRoutes(
			$moduleHandler,
			new HookMenuRegistry($moduleHandler, new NullBackend('foo')),
		);
		$collection = new RouteCollection();
		$collection->add(
			'core.parent',
			(new Route('/admin/config/core-parent'))
				->setDefault('_form', 'Core\\Form')
				->setRequirement('_permission', 'administer site configuration'),
		);

		$sut->onAlterRoutes(new RouteBuildEvent($collection));

		$byPath = [];
		foreach ($collection->all() as $route) {
			$byPath[$route->getPath()] = $route;
		}
		self::assertArrayHasKey('/admin/config/example/settings', $byPath);
		self::assertEquals(
			$byPath['/admin/config/example']->getRequirements(),
			$byPath['/admin/config/example/settings']->getRequirements(),
		);
		self::assertSame(
			$byPath['/admin/config/example']->getDefault('_menu_callback') ??
				$byPath['/admin/config/example']->getDefault('_form'),
			$byPath['/admin/config/example/settings']->getDefault('_menu_callback') ??
				$byPath['/admin/config/example/settings']->getDefault('_form'),
		);
		self::assertArrayHasKey('/admin/config/core-parent/settings', $byPath);
		self::assertSame(
			'Core\\Form',
			$byPath['/admin/config/core-parent/settings']->getDefault('_form'),
		);
		self::assertArrayNotHasKey('/orphan', $byPath);
	}

	public function testAnEmptyPermissionRequiresOneNobodyHolds(): void
	{
		require_once __DIR__ . '/fixtures/empty_permission_menu.php';
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler
			->method('invokeAllWith')
			->willReturnCallback(static function (string $hook, callable $callback): void {
				if ($hook === 'menu') {
					$callback('empty_permission_menu_menu', 'empty_permission_menu');
				}
			});
		$sut = new HookMenuRoutes(
			$moduleHandler,
			new HookMenuRegistry($moduleHandler, new NullBackend('foo')),
		);
		$collection = new RouteCollection();

		$sut->onAlterRoutes(new RouteBuildEvent($collection));

		self::assertSame(
			'anachron empty permission',
			array_values($collection->all())[0]->getRequirement('_permission'),
		);
	}

	public function testAnOptionalPageParameterDoesNotRepeatAPlaceholderTheAccessArgumentsAdded(): void
	{
		require_once __DIR__ . '/fixtures/optional_arg_menu.php';
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler
			->method('invokeAllWith')
			->willReturnCallback(static function (string $hook, callable $callback): void {
				if ($hook === 'menu') {
					$callback('optional_arg_menu_menu', 'optional_arg_menu');
				}
			});
		$sut = new HookMenuRoutes(
			$moduleHandler,
			new HookMenuRegistry($moduleHandler, new NullBackend('foo')),
		);
		$collection = new RouteCollection();

		$sut->onAlterRoutes(new RouteBuildEvent($collection));

		$route = array_values($collection->all())[0];
		self::assertSame('/optional/switch/{arg2}', $route->getPath());
	}

	public function testAMenuAlterAddsAnItemToItsModuleAndKeepsTheOwnerOfAChangedItem(): void
	{
		require_once __DIR__ . '/fixtures/menu_alter_menu.php';
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler
			->method('invokeAllWith')
			->willReturnCallback(static function (string $hook, callable $callback): void {
				if ($hook === 'menu') {
					$callback('menu_alter_base_menu', 'menu_alter_base');
				} elseif ($hook === 'menu_alter') {
					$callback('menu_alter_added_menu_alter', 'menu_alter_added');
				}
			});
		$sut = new HookMenuRoutes(
			$moduleHandler,
			new HookMenuRegistry($moduleHandler, new NullBackend('foo')),
		);
		$collection = new RouteCollection();

		$sut->onAlterRoutes(new RouteBuildEvent($collection));

		$byPath = [];
		foreach ($collection->all() as $route) {
			$byPath[$route->getPath()] = $route;
		}
		self::assertArrayHasKey('/alter/added', $byPath);
		self::assertSame('menu_alter_added', $byPath['/alter/added']->getOption('module'));
		self::assertSame(
			'menu_alter_altered_page',
			$byPath['/alter/base']->getDefault('_menu_callback'),
		);
		self::assertSame('menu_alter_base', $byPath['/alter/base']->getOption('module'));
	}
}

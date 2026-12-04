<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\filter\Entity\FilterFormat;
use Drupflare\Anachron\Drupal\Entity\Role;
use Drupflare\Anachron\Drupal\Menu\LegacyMenu;
use Drupflare\Anachron\Drupal\Path\CurrentPathStack;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

require_once __DIR__ . '/../../../../../src/Drupal/constants/bootstrap.php';
// The unit bootstrap does not map the filter module's namespace.
require_once __DIR__ .
	'/../../../../../vendor/drupal/core/modules/filter/src/FilterFormatInterface.php';
require_once __DIR__ .
	'/../../../../../vendor/drupal/core/modules/filter/src/Entity/FilterFormat.php';
// Global functions, because hooks are called by name.
require_once __DIR__ . '/fixtures/hooks.php';
require_once __DIR__ . '/../../../../../src/Drupal/constants/file.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/ranked.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/form.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/variable.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/theme.php';

final class MenuTest extends TestCase
{
	public function testMenuCacheClearResetsAManagerThatHasNoCachedDiscovery(): void
	{
		$manager = new class {
			public int $resets = 0;

			public function resetDefinitions(): void
			{
				$this->resets++;
			}
		};
		$container = new ContainerBuilder();
		$container->set('plugin.manager.menu.link', $manager);
		Drupal::setContainer($container);

		LegacyMenu::menuCacheClear();

		$this->assertSame(1, $manager->resets);
	}

	/**
	 * @var array<string, mixed>
	 */
	private array $server = [];

	private ?Request $request = null;

	protected function setUp(): void
	{
		$this->server = $_SERVER;
		$this->containerTailCoreA([]);
	}

	protected function tearDown(): void
	{
		$this->tearDownTailCoreA();
		$this->tearDownTailCoreB();
		$this->tearDownTailSite();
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

	public function testMenuNameMappingFollowsTheDesignAnswer(): void
	{
		self::assertSame('main', LegacyMenu::d11Name('main-menu'));
		self::assertSame('account', LegacyMenu::d11Name('user-menu'));
		self::assertSame('admin', LegacyMenu::d11Name('management'));
		self::assertSame('tools', LegacyMenu::d11Name('navigation'));
		self::assertSame('custom', LegacyMenu::d11Name('custom'));
		self::assertSame('user-menu', LegacyMenu::d7Name('account'));
	}

	public function testLegacyMenuOptionsSkipItemAndItsSubtree(): void
	{
		$tree = [
			[
				'link' => ['mlid' => 1, 'link_title' => 'Edited'],
				'below' => [['link' => ['mlid' => 2, 'link_title' => 'Child'], 'below' => []]],
			],
			['link' => ['mlid' => 3, 'link_title' => 'Other'], 'below' => []],
		];
		$options = [];

		LegacyMenu::parentOptions($tree, 'Main', 'main-menu', 1, $options);

		self::assertSame(['main-menu:3' => '<Main> Other'], $options);
	}

	public function testLegacyMenuHookReceivesItsItemArgument(): void
	{
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler
			->method('invokeAllWith')
			->willReturnCallback(static function (string $hook, callable $callback): void {
				$callback(static fn() => null, 'd7sitetest');
			});
		$this->container(['module_handler' => $moduleHandler]);
		$GLOBALS['d7site_hook_calls'] = [];

		$item = ['mlid' => 9, 'link_path' => 'node/1'];
		$method = new \ReflectionMethod(LegacyMenu::class, 'invokeHook');
		$method->invoke(null, 'd7site_test_hook', $item);

		self::assertSame([$item], $GLOBALS['d7site_hook_calls']);
	}

	public function testMenuCacheClearWithoutCachesIsANoOp(): void
	{
		$this->container([]);

		self::assertNull(menu_cache_clear_all());
	}

	public function testDrupalHelpArgPadsToTwelveEntries(): void
	{
		$arg = drupal_help_arg(['node', '5']);
		self::assertCount(12, $arg);
		self::assertSame(['node', '5'], array_slice($arg, 0, 2));
	}

	public function testThemeMenuTreeWrapsTheTree(): void
	{
		$this->assertSame(
			'<ul class="menu"><li>a</li></ul>',
			theme_menu_tree(['tree' => '<li>a</li>']),
		);
	}

	public function testMenuUnserializeSwapsPositionsForValues(): void
	{
		$data = serialize(['plain', 1]);
		$this->assertSame(
			['plain', 'node/5'],
			menu_unserialize($data, [0 => 'node', 1 => 'node/5']),
		);
	}

	public function testMenuGetAncestorsListsCandidatePatterns(): void
	{
		$state = $this->createMock(StateInterface::class);
		$state->method('get')->willReturnCallback(fn($key, $default) => $default);
		$this->useServices(['state' => $state]);

		$this->assertSame(['node/5', 'node/%', 'node'], menu_get_ancestors(['node', '5']));
	}

	public function testMenuItemLocalizeTranslatesTitleWithArguments(): void
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translate')
			->willReturnCallback(fn($string, $args = []) => strtr($string, $args));
		$this->useServices(['string_translation' => $translation]);

		$item = [
			'title' => 'Hi @name',
			'title_callback' => 't',
			'title_arguments' => serialize(['@name' => 'Ann']),
			'options' => [],
			'description' => '',
		];
		_menu_item_localize($item, []);
		$this->assertSame('Hi Ann', $item['title']);
	}

	public function testMenuLinkMapTranslateRunsToArgFunction(): void
	{
		$map = ['menu', 'a', 'b'];
		_menu_link_map_translate(
			$map,
			serialize([
				1 => 'Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7\menu_test_d7tail_test_tail_to_arg',
			]),
		);
		$this->assertSame(['menu', 'a/b', 'b'], $map);
	}

	public function testMenuTranslateChecksAccessAndFillsHref(): void
	{
		$item = [
			'path' => 'node/%',
			'number_parts' => 2,
			'load_functions' => '',
			'access_callback' => '1',
			'access_arguments' => '',
			'title_callback' => '',
			'title' => 'Node',
			'options' => [],
			'tab_root' => 'node/%',
			'tab_parent' => '',
		];
		$this->assertSame(['node', '5'], _menu_translate($item, ['node', '5']));
		$this->assertSame('node/5', $item['href']);
		$this->assertTrue($item['access']);
	}

	public function testMenuLinkTranslateExternalKeepsPath(): void
	{
		$item = [
			'external' => 1,
			'link_path' => 'https://example.test/',
			'link_title' => 'Example',
			'options' => [],
		];
		$this->assertSame([], _menu_link_translate($item));
		$this->assertSame('https://example.test/', $item['href']);
		$this->assertSame('Example', $item['title']);
		$this->assertSame(1, $item['access']);
	}

	public function testActiveHandlerReturnsPageCallbackResult(): void
	{
		LegacyMenu::getItem('d7tail/page', [
			'access' => true,
			'include_file' => '',
			'page_callback' =>
				'Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7\menu_test_d7tail_test_page',
			'page_arguments' => ['x'],
			'delivery_callback' => null,
		]);
		$this->assertSame('page:x', menu_execute_active_handler('d7tail/page', false));
	}

	public function testActiveHandlerThrowsForDeniedPageWhenDelivering(): void
	{
		LegacyMenu::getItem('d7tail/denied', [
			'access' => false,
			'include_file' => '',
			'page_callback' =>
				'Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7\menu_test_d7tail_test_page',
			'page_arguments' => ['x'],
			'delivery_callback' => null,
		]);
		$this->expectException(AccessDeniedHttpException::class);
		menu_execute_active_handler('d7tail/denied', true);
	}

	public function testSetActiveItemSetsCurrentPath(): void
	{
		$path = $this->createMock(CurrentPathStack::class);
		$path->expects($this->once())->method('setPath')->with('node/3');
		$this->useServices(['path.current' => $path]);

		menu_set_active_item('node/3');
	}

	public function testMenuCacheClearDeletesMenuBin(): void
	{
		$bin = $this->createMock(CacheBackendInterface::class);
		$bin->expects($this->once())->method('deleteAll');
		$this->useServices(['cache.menu' => $bin]);

		menu_cache_clear('navigation');
	}

	protected function tearDownTailCoreA(): void
	{
		$_SERVER = $this->server;
		drupal_save_session(true);
		LegacyPageState::reset();
		unset(
			$GLOBALS['timers'],
			$_GET['order'],
			$_GET['sort'],
			$_GET['q'],
			$_GET['page'],
			$_POST['form_build_id'],
		);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function containerTailCoreA(array $services): void
	{
		$this->request ??= Request::create('/');
		$requestStack = new RequestStack();
		$requestStack->push($this->request);
		$services += [
			'request_stack' => $requestStack,
			'state' => new class {
				public function get($name, $default = null)
				{
					return $default;
				}
			},
			'config.factory' => new class {
				public function get($name)
				{
					return new class {
						public function get($key)
						{
							return null;
						}
					};
				}
			},
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id] ?? null);
		Drupal::setContainer($container);
	}

	protected function tearDownTailCoreB(): void
	{
		\Drupal::unsetContainer();
		parent::tearDown();
	}

	protected function tearDownTailSite(): void
	{
		\Drupal::unsetContainer();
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

function menu_test_d7tail_test_tail_to_arg($arg, $map, $index)
{
	return implode('/', array_slice($map, $index));
}

function menu_test_d7tail_test_page($value)
{
	return "page:$value";
}

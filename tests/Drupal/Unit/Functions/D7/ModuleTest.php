<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

require_once __DIR__ . '/../../../../../src/Drupal/functions/module.php';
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

use Drupal;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ExtensionList;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Drupal\filter\Entity\FilterFormat;
use Drupflare\Anachron\Drupal\Entity\Role;
use Drupflare\Anachron\Drupal\Extension\BuildModules;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Drupflare\Anachron\Php\CompatibilityRecord;

final class ModuleTest extends TestCase
{
	/**
	 * @var array<string, mixed>
	 */
	private array $server = [];

	private ?Request $request = null;

	protected function setUp(): void
	{
		$this->setUpCore();
		$this->setUpTailCoreA();
		Drupal::unsetContainer();
		$this->record(dirname(__DIR__, 5));
	}

	protected function tearDown(): void
	{
		BuildModules::reset();
		$this->tearDownCore();
		$this->tearDownTailCoreA();
		$this->tearDownTailCoreB();
		$this->tearDownTailSite();
	}

	private function record(?string $root): void
	{
		BuildModules::record(
			[
				'compilealpha' => [
					'pathname' => 'tests/fixtures/compile/compilealpha/compilealpha.info.yml',
					'filename' => 'compilealpha.module',
				],
				'compilebeta' => [
					'pathname' => 'tests/fixtures/compile/compilebeta/compilebeta.info.yml',
					'filename' => 'compilebeta.module',
				],
			],
			$root,
		);
	}

	public function testModuleHookReadsTheModuleFileWhileTheContainerCompiles(): void
	{
		self::assertTrue(module_hook('compilealpha', 'menu'));
		self::assertFalse(module_hook('compilebeta', 'greet'));
	}

	public function testModuleImplementsListsTheModulesThatDefineTheHook(): void
	{
		self::assertSame(['compilealpha', 'compilebeta'], module_implements('menu'));
		self::assertSame(['compilealpha'], module_implements('greet'));
	}

	public function testModuleInvokeCallsTheImplementationOrReturnsNull(): void
	{
		self::assertSame('hi x', module_invoke('compilealpha', 'greet', 'x'));
		self::assertNull(module_invoke('compilebeta', 'greet', 'x'));
	}

	public function testModuleInvokeAllMergesTheResultsAsDrupalSevenDid(): void
	{
		self::assertSame(['alpha', 'beta'], module_invoke_all('menu'));
	}

	public function testWithoutTheModuleRootTheCompileAnswerIsARefusalNotASilentFalse(): void
	{
		$this->record(null);
		$this->expectException(\BadFunctionCallException::class);
		module_hook('compilealpha', 'menu');
	}

	public function testDrupalRequiredModulesIncludesModulesMarkedRequired(): void
	{
		$modules = $this->createMock(ExtensionList::class);
		$modules->method('getList')->willReturn([
			'system' => $this->extension('core/modules/system/system.info.yml', [
				'required' => true,
			]),
			'node' => $this->extension('core/modules/node/node.info.yml', []),
		]);
		$this->installProfile('minimal', ['extension.list.module' => $modules]);

		$required = drupal_required_modules();

		$this->assertSame('minimal', $required[0]);
		$this->assertContains('system', $required);
		$this->assertNotContains('node', $required);
	}

	public function testModuleEnableReturnsFalseForMissingModule(): void
	{
		$extensions = $this->createMock(ModuleExtensionList::class);
		$extensions->method('exists')->willReturn(false);
		$installer = $this->createMock(ModuleInstallerInterface::class);
		$installer->expects($this->never())->method('install');
		$this->container([
			'extension.list.module' => $extensions,
			'module_installer' => $installer,
		]);

		self::assertFalse(module_enable(['nope']));
	}

	public function testModuleEnableInstallsEachModuleOnceWithDependencies(): void
	{
		$extensions = $this->createMock(ModuleExtensionList::class);
		$extensions->method('exists')->willReturn(true);
		$installer = $this->createMock(ModuleInstallerInterface::class);
		$installer
			->expects($this->once())
			->method('install')
			->with(['views'], true);
		$this->container([
			'extension.list.module' => $extensions,
			'module_installer' => $installer,
		]);

		self::assertTrue(module_enable(['views', 'views']));
	}

	public function testModuleDisableUninstallsOnlyInstalledModules(): void
	{
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler->method('moduleExists')->willReturnCallback(fn($m) => $m === 'block');
		$installer = $this->createMock(ModuleInstallerInterface::class);
		$installer
			->expects($this->once())
			->method('uninstall')
			->with(['block'], true);
		$this->container(['module_handler' => $moduleHandler, 'module_installer' => $installer]);

		self::assertTrue(module_disable(['block', 'gone']));
	}

	public function testSystemListResetClearsModuleAndThemeLists(): void
	{
		$modules = $this->createMock(ExtensionList::class);
		$modules->expects(self::once())->method('reset')->willReturnSelf();
		$themes = $this->createMock(ExtensionList::class);
		$themes->expects(self::once())->method('reset')->willReturnSelf();
		$backend = $this->createMock(CacheBackendInterface::class);
		$backend->expects(self::atLeastOnce())->method('deleteAll');
		$this->containerTailCoreA([
			'extension.list.module' => $modules,
			'extension.list.theme' => $themes,
			'cache.bootstrap' => $backend,
		]);
		system_list_reset();
	}

	public function testSystemListIsEmptyWithoutModulesOrThemes(): void
	{
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler->method('getModuleList')->willReturn([]);
		$themeHandler = $this->createMock(ThemeHandlerInterface::class);
		$themeHandler->method('listInfo')->willReturn([]);
		$this->useServices([
			'module_handler' => $moduleHandler,
			'theme_handler' => $themeHandler,
			'extension.list.module' => $this->createMock(ModuleExtensionList::class),
		]);

		$this->assertSame([], system_list('bootstrap'));
		$this->assertSame([], system_list('module_enabled'));
		$this->assertNull(system_list('unknown'));
	}

	public function testModuleBuildDependenciesOrdersRequiredModules(): void
	{
		$files = [
			'a' => (object) ['name' => 'a', 'info' => ['dependencies' => ['b']]],
			'b' => (object) ['name' => 'b', 'info' => []],
		];
		$files = _module_build_dependencies($files);
		$this->assertSame(['b'], array_keys($files['a']->requires));
		$this->assertSame(['a'], array_keys($files['b']->required_by));
		$this->assertSame(0, $files['b']->sort);
		$this->assertSame(-1, $files['a']->sort);
	}

	protected function setUpCore(): void
	{
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		unset($GLOBALS['theme'], $GLOBALS['theme_key']);
	}

	protected function tearDownCore(): void
	{
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		drupal_page_is_cacheable(true);
	}

	/**
	 * @param array<string, mixed> $info
	 */
	private function extension(string $pathname, array $info): Extension
	{
		$extension = (new ReflectionClass(Extension::class))->newInstanceWithoutConstructor();
		(new ReflectionProperty(Extension::class, 'pathname'))->setValue($extension, $pathname);
		$extension->info = $info;
		return $extension;
	}

	/**
	 * @param array<string, object> $services
	 */
	private function installProfile(string $profile, array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('getParameter')->with('install_profile')->willReturn($profile);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		Drupal::setContainer($container);
	}

	public function testModuleImplementsWriteCacheRecordsARefusal(): void
	{
		CompatibilityRecord::reset();
		module_implements_write_cache();
		$entries = CompatibilityRecord::all();
		$this->assertSame('module_implements_write_cache()', $entries[0]['shim']);
		$this->assertSame(CompatibilityRecord::REFUSED, $entries[0]['outcome']);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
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

	protected function setUpTailCoreA(): void
	{
		$this->server = $_SERVER;
		$this->containerTailCoreA([]);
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

	/**
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	protected function tearDownTailSite(): void
	{
		\Drupal::unsetContainer();
	}

	public function testModuleImplementsLeavesOutAModuleWhoseImplementationIsAClassMethod(): void
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler
			->method('invokeAllWith')
			->willReturnCallback(static function (string $hook, callable $callback): void {
				$callback(static fn() => null, 'str');
				$callback(static fn() => null, 'classonly');
				$callback('strlen', 'named');
			});
		$this->useServices(['module_handler' => $handler]);

		self::assertSame(['str', 'named'], module_implements('contains'));
	}
}

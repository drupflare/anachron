<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Extension\ThemeInstallerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Theme\ActiveTheme;
use Drupal\Core\Theme\Registry;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ThemeTest extends TestCase
{
	/**
	 * @var array<string, mixed>
	 */
	private array $server = [];

	private ?Request $request = null;

	protected function setUp(): void
	{
		$this->server = $_SERVER;
		$this->container([]);
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		unset($GLOBALS['theme'], $GLOBALS['theme_key']);
	}

	protected function tearDown(): void
	{
		$_SERVER = $this->server;
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		drupal_page_is_cacheable(true);
		unset(
			$GLOBALS['timers'],
			$_GET['order'],
			$_GET['sort'],
			$_GET['q'],
			$_GET['page'],
			$_POST['form_build_id'],
		);
		Drupal::unsetContainer();
		parent::tearDown();
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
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

	private function createStringTranslation(): TranslationInterface
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translateString')
			->willReturnCallback(fn($markup) => $markup->getUntranslatedString());
		return $translation;
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function config(array $values): ImmutableConfig
	{
		$config = $this->createMock(ImmutableConfig::class);
		$config->method('get')->willReturnCallback(fn($key) => $values[$key] ?? null);
		return $config;
	}

	/**
	 * @param array<string, array<string, mixed>> $configs
	 */
	private function configFactory(array $configs): ConfigFactoryInterface
	{
		$factory = $this->createMock(ConfigFactoryInterface::class);
		$factory
			->method('get')
			->willReturnCallback(fn($name) => $this->config($configs[$name] ?? []));
		return $factory;
	}

	/**
	 * @param array<string, array<string, mixed>> $configs
	 */
	private function configFactoryKeyed(array $configs): ConfigFactoryInterface
	{
		$factory = $this->createMock(ConfigFactoryInterface::class);
		$factory->method('get')->willReturnCallback(function (string $name) use ($configs) {
			$values = $configs[$name] ?? [];
			$config = $this->createMock(ImmutableConfig::class);
			$config->method('get')->willReturnCallback(fn($key = '') => $values[$key] ?? null);
			return $config;
		});
		return $factory;
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		Drupal::setContainer($container);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServicesKeyed(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	private function useRequest(Request $request): void
	{
		$this->useServicesKeyed(['request_stack' => $this->stackWith($request)]);
	}

	private function stackWith(Request $request): RequestStack
	{
		$stack = new RequestStack();
		$stack->push($request);
		return $stack;
	}

	public function testDrupalThemeRebuildResetsTheRegistry(): void
	{
		$registry = $this->createMock(Registry::class);
		$registry->expects($this->once())->method('reset');
		$this->useServices(['theme.registry' => $registry]);

		drupal_theme_rebuild();
	}

	public function testDrupalThemeInitializeSetsTheGlobalThemeNames(): void
	{
		$active = $this->createMock(ActiveTheme::class);
		$active->method('getName')->willReturn('olivero');
		$manager = $this->createMock(ThemeManagerInterface::class);
		$manager->method('getActiveTheme')->willReturn($active);
		$this->useServices(['theme.manager' => $manager]);

		drupal_theme_initialize();

		$this->assertSame('olivero', $GLOBALS['theme']);
		$this->assertSame('olivero', $GLOBALS['theme_key']);
	}

	public function testThemeGetRegistryReturnsTheRegistryArray(): void
	{
		$registry = $this->createMock(Registry::class);
		$registry->method('get')->willReturn(['page' => ['variables' => []]]);
		$this->useServices(['theme.registry' => $registry]);

		$this->assertSame(['page' => ['variables' => []]], theme_get_registry());
	}

	public function testThemeEnableInstallsTheListedThemes(): void
	{
		$installer = $this->createMock(ThemeInstallerInterface::class);
		$installer
			->expects($this->once())
			->method('install')
			->with(['olivero']);
		$this->useServices(['theme_installer' => $installer]);

		theme_enable(['olivero']);
	}

	public function testThemeEnableInstallsTheSuccessorOfADrupalSevenCoreTheme(): void
	{
		require_once __DIR__ . '/../../../../../src/Drupal/functions/variable.php';
		$installer = $this->createMock(ThemeInstallerInterface::class);
		$installer
			->expects($this->once())
			->method('install')
			->with(['claro', 'mine']);
		$this->useServices(['theme_installer' => $installer]);

		theme_enable(['seven', 'mine']);
	}

	public function testThemeDisableUninstallsThemesThatAreNotTheDefault(): void
	{
		$installer = $this->createMock(ThemeInstallerInterface::class);
		$installer
			->expects($this->once())
			->method('uninstall')
			->with(['olivero']);
		$this->useServices([
			'config.factory' => $this->configFactory(['system.theme' => ['default' => 'bartik']]),
			'theme_installer' => $installer,
		]);

		theme_disable(['olivero']);
	}

	public function testThemeDisableKeepsDrupal7PrecedenceQuirkForTheDefaultTheme(): void
	{
		$installer = $this->createMock(ThemeInstallerInterface::class);
		$installer
			->expects($this->once())
			->method('uninstall')
			->with(['bartik']);
		$this->useServices([
			'config.factory' => $this->configFactory(['system.theme' => ['default' => 'bartik']]),
			'theme_installer' => $installer,
		]);

		theme_disable(['bartik', 'olivero']);
	}

	public function testThemeLinksRendersAListWithFirstAndLastClasses(): void
	{
		$this->useServices(['string_translation' => $this->createStringTranslation()]);

		$html = theme_links([
			'links' => ['a' => ['title' => '<b>x</b>', 'html' => true]],
			'attributes' => [],
			'heading' => '',
		]);

		$this->assertSame(
			'<ul><li class="a first last"><span><b>x</b></span></li>' . "\n" . '</ul>',
			$html,
		);
	}

	public function testThemeTableCellRendersTdAndTh(): void
	{
		self::assertSame('<td>x</td>', _theme_table_cell('x'));
		self::assertSame('<th>x</th>', _theme_table_cell('x', true));
		$cell = _theme_table_cell(['data' => 'y', 'header' => true, 'class' => 'c']);
		self::assertStringStartsWith('<th', $cell);
		self::assertStringEndsWith('>y</th>', $cell);
	}

	public function testDrupalThemeAccessAllowsEnabledAndAdminThemesOnly(): void
	{
		$this->useServicesKeyed([
			'config.factory' => $this->configFactoryKeyed(['system.theme' => ['admin' => 'claro']]),
		]);

		$this->assertTrue(drupal_theme_access((object) ['name' => 'olivero', 'status' => 1]));
		$this->assertTrue(drupal_theme_access((object) ['name' => 'claro', 'status' => 0]));
		$this->assertFalse(drupal_theme_access((object) ['name' => 'old', 'status' => 0]));
	}

	public function testTemplateProcessPageKeepsVariablesAlreadySet(): void
	{
		$variables = [
			'breadcrumb' => 'crumbs',
			'title' => 'Title',
			'messages' => 'msg',
			'show_messages' => true,
		];
		template_process_page($variables);

		$this->assertSame(
			[
				'breadcrumb' => 'crumbs',
				'title' => 'Title',
				'messages' => 'msg',
				'show_messages' => true,
			],
			$variables,
		);
	}

	public function testTemplateProcessPageLeavesMessagesEmptyWhenHidden(): void
	{
		$variables = ['breadcrumb' => 'crumbs', 'title' => 'Title', 'show_messages' => false];
		template_process_page($variables);

		$this->assertSame('', $variables['messages']);
	}

	public function testThemeImageBuildsAnImgElement(): void
	{
		$generator = $this->createMock(FileUrlGeneratorInterface::class);
		$generator
			->method('generateAbsoluteString')
			->with('public://a.png')
			->willReturn('/files/a.png');
		$this->useServicesKeyed(['file_url_generator' => $generator]);

		$this->assertSame(
			'<img src="/files/a.png" alt="A" />',
			theme_image(['path' => 'public://a.png', 'attributes' => [], 'alt' => 'A']),
		);
	}

	public function testThemeLoadRegistryReturnsTheActiveRegistry(): void
	{
		$registry = $this->createMock(Registry::class);
		$registry->method('get')->willReturn(['page' => ['type' => 'module']]);
		$this->useServicesKeyed(['theme.registry' => $registry]);

		$this->assertSame(
			['page' => ['type' => 'module']],
			_theme_load_registry((object) ['name' => 'olivero']),
		);
	}

	public function testThemeTableRendersHeaderRowsAndStriping(): void
	{
		$this->useRequest(Request::create('/'));
		$html = theme_table([
			'header' => ['Name', 'Size'],
			'rows' => [['a', '1'], [['data' => 'b'], '2']],
			'attributes' => [],
			'caption' => null,
			'colgroups' => [],
			'sticky' => false,
			'empty' => '',
		]);

		$this->assertStringContainsString(
			'<thead><tr><th>Name</th><th>Size</th> </tr></thead>',
			$html,
		);
		$this->assertStringContainsString('<tr class="odd"><td>a</td><td>1</td> </tr>', $html);
		$this->assertStringContainsString('<tr class="even"><td>b</td><td>2</td> </tr>', $html);
	}
}

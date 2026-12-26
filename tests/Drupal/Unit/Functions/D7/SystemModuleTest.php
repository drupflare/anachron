<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\TitleResolverInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Datetime\Entity\DateFormat;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ExtensionList;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Url;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupflare\Anachron\Drupal\Form\ArrayAccessFormState;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Schema;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\State\State;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Database\Query\Select;
use Drupal\Core\File\FileSystemInterface;

require_once __DIR__ . '/../../../../../src/Drupal/functions/ranked.php';
require_once __DIR__ . '/../../../../../src/Drupal/constants/file.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/form.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/variable.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/theme.php';

final class SystemModuleTest extends TestCase
{
	/**
	 * @var array<string, mixed>
	 */
	private array $server = [];

	private ?Request $request = null;

	private string $tempRoot = '';

	protected function setUp(): void
	{
		$this->setUpCore();
		$this->setUpTailCoreA();
	}

	protected function tearDown(): void
	{
		$this->tearDownCore();
		$this->tearDownTailCoreA();
		$this->tearDownTailCoreB();
		$this->tearDownTailFile();
	}

	public function testSystemRebuildThemeDataReturnsD7ObjectsWithStatus(): void
	{
		$themes = $this->createMock(ExtensionList::class);
		$themes->expects($this->once())->method('reset')->willReturnSelf();
		$themes->method('getList')->willReturn([
			'olivero' => $this->extension('core/themes/olivero/olivero.info.yml', [
				'name' => 'Olivero',
			]),
			'stark' => $this->extension('core/themes/stark/stark.info.yml', ['name' => 'Stark']),
		]);
		$this->useServices([
			'extension.list.theme' => $themes,
			'config.factory' => $this->configFactory([
				'core.extension' => ['theme' => ['olivero' => 0]],
			]),
		]);

		$result = system_rebuild_theme_data();

		$this->assertSame(['olivero', 'stark'], array_keys($result));
		$this->assertSame(1, $result['olivero']->status);
		$this->assertSame(0, $result['stark']->status);
		$this->assertSame('theme', $result['olivero']->type);
		$this->assertSame('core/themes/olivero/olivero.info.yml', $result['olivero']->filename);
	}

	public function testSystemSortModulesByInfoNameIgnoresCase(): void
	{
		$modules = [
			'b' => (object) ['info' => ['name' => 'beta']],
			'a' => (object) ['info' => ['name' => 'Alpha']],
			'c' => (object) ['info' => ['name' => 'Charlie']],
		];

		uasort($modules, 'system_sort_modules_by_info_name');

		$this->assertSame(['a', 'b', 'c'], array_keys($modules));
	}

	public function testSystemGetDateTypesReturnsTheThreeLockedTypes(): void
	{
		$this->useServices(['string_translation' => $this->createStringTranslation()]);

		$types = system_get_date_types();

		$this->assertSame(['long', 'medium', 'short'], array_keys($types));
		$this->assertSame('Short', system_get_date_types('short')['title']);
		$this->assertFalse(system_get_date_types('unknown'));
	}

	public function testSystemGetDateFormatsGroupsEntityPatternsByType(): void
	{
		$format = $this->createMock(DateFormat::class);
		$format->method('getPattern')->willReturn('m/d/Y');
		$format->method('isLocked')->willReturn(true);
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('loadMultiple')->willReturn(['short' => $format]);
		$types = $this->createMock(EntityTypeManagerInterface::class);
		$types->method('getStorage')->with('date_format')->willReturn($storage);
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository->method('getEntityTypeFromClass')->willReturn('date_format');
		$this->useServices([
			'entity_type.repository' => $repository,
			'entity_type.manager' => $types,
		]);

		$formats = system_get_date_formats();

		$this->assertSame(
			[
				'dfid' => 1,
				'format' => 'm/d/Y',
				'type' => 'short',
				'locales' => [],
				'locked' => 1,
				'module' => 'system',
				'is_new' => false,
			],
			$formats['short']['m/d/Y'],
		);
	}

	public function testSystemSettingsFormAddsSubmitHandlerButtonAndTheme(): void
	{
		$this->useServices([
			'string_translation' => $this->createStringTranslation(),
			'request_stack' => new RequestStack(),
		]);

		$form = system_settings_form(['site_name' => ['#type' => 'textfield']]);

		$this->assertSame('submit', $form['actions']['submit']['#type']);
		$this->assertContains('system_settings_form_submit', $form['#submit']);
		$this->assertSame('system_settings_form', $form['#theme']);
	}

	public function testSystemSettingsFormSubmitSavesEachValueThroughVariableSet(): void
	{
		$state = $this->createMock(StateInterface::class);
		$state->expects($this->once())->method('set')->with('site_name', 'Demo');
		$messenger = $this->createMock(MessengerInterface::class);
		$messenger->method('all')->willReturn([]);
		$this->useServices(['state' => $state, 'messenger' => $messenger]);
		$formState = new ArrayAccessFormState();
		$formState->setValues([
			'op' => 'Save configuration',
			'form_token' => 'token',
			'form_build_id' => 'build',
			'form_id' => 'form',
			'site_name' => 'Demo',
		]);

		system_settings_form_submit([], $formState);
	}

	public function testConfirmFormBuildsTheDrupal7ConfirmArray(): void
	{
		unset($_GET['destination']);
		$routeMatch = $this->createMock(RouteMatchInterface::class);
		$routeMatch->method('getRouteObject')->willReturn(null);
		$this->useServices([
			'string_translation' => $this->createStringTranslation(),
			'title_resolver' => $this->createMock(TitleResolverInterface::class),
			'current_route_match' => $routeMatch,
			'request_stack' => new RequestStack(),
			'path.validator' => $this->createMock(PathValidatorInterface::class),
		]);

		$form = confirm_form([], 'Delete it?', 'node/1');

		$this->assertSame('node/1', $form['actions']['cancel']['#href']);
		$this->assertInstanceOf(Url::class, $form['actions']['cancel']['#url']);
		$this->assertSame('hidden', $form['confirm']['#type']);
		$this->assertContains('confirmation', $form['#attributes']['class']);
		$this->assertSame('confirm_form', $form['#theme']);
	}

	public function testSystemTimeZonesLabelsEachRegionWithItsCurrentTime(): void
	{
		$state = $this->createMock(State::class);
		$state
			->method('get')
			->willReturnCallback(fn(string $key, mixed $default = null) => $default);
		$formatter = $this->createMock(DateFormatterInterface::class);
		$formatter
			->method('format')
			->willReturnCallback(
				fn(
					int $timestamp,
					string $type,
					string $format,
					?string $zone,
				): string => "$zone|$format",
			);
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translateString')
			->willReturnCallback(
				fn(TranslatableMarkup $markup): string => $markup->getUntranslatedString(),
			);
		$time = $this->createMock(TimeInterface::class);
		$time->method('getRequestTime')->willReturn(0);
		$this->useServicesPast([
			'state' => $state,
			'date.formatter' => $formatter,
			'datetime.time' => $time,
			'string_translation' => $translation,
		]);

		$zones = system_time_zones(true);

		$this->assertSame('- None selected -', $zones['']);
		$this->assertSame(
			'Europe/London: Europe/London|l, F j, Y - H:i O',
			$zones['Europe/London'],
		);
		$this->assertArrayHasKey('UTC', $zones);
	}

	public function testSystemRebuildThemeDataReturnsNamedThemeObjects(): void
	{
		$extension = $this->createMock(Extension::class);
		$extension->method('getPathname')->willReturn('core/themes/olivero/olivero.info.yml');
		$extension->info = ['name' => 'Olivero'];
		$themes = $this->createMock(ExtensionList::class);
		$themes->method('reset')->willReturnSelf();
		$themes->method('getList')->willReturn(['olivero' => $extension]);
		$this->container(['extension.list.theme' => $themes]);

		$data = _system_rebuild_theme_data();
		self::assertSame('olivero', $data['olivero']->name);
		self::assertSame('core/themes/olivero/olivero.info.yml', $data['olivero']->filename);
		self::assertSame(['name' => 'Olivero'], $data['olivero']->info);
	}

	public function testSystemDateFormatLocaleIsFalseWithoutTheLocaleTable(): void
	{
		$this->useServices([]);
		$this->useDatabase($this->database(tableExists: false));

		$this->assertFalse(system_date_format_locale('en', 'short'));
	}

	public function testSystemAdminMenuBlockReturnsNoLinks(): void
	{
		$this->assertSame([], system_admin_menu_block(['path' => 'admin/config']));
	}

	public function testImageGdCheckSettingsReportsGdAvailability(): void
	{
		$this->assertSame(function_exists('imagegd2'), image_gd_check_settings());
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

	public function testThemeSettingsPathRejectsALocalPathThatRealpathLeavesUnchanged(): void
	{
		$files = $this->createMock(FileSystemInterface::class);
		$files->method('realpath')->willReturnArgument(0);
		$this->useServices(['file_system' => $files]);
		$this->assertFalse(_system_theme_settings_validate_path('/etc/passwd'));
	}

	public function testThemeSettingsPathKeepsAFileThatExists(): void
	{
		$logo = tempnam(sys_get_temp_dir(), 'logo');
		$files = $this->createMock(FileSystemInterface::class);
		$files
			->method('realpath')
			->willReturnCallback(static fn(string $uri): string => '/srv/' . ltrim($uri, '/'));
		$this->useServices(['file_system' => $files]);
		$this->assertSame($logo, _system_theme_settings_validate_path($logo));
		unlink($logo);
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
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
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
	private function useServicesPast(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn(string $id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	protected function setUpTailCoreA(): void
	{
		$this->server = $_SERVER;
		$this->container([]);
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
	private function container(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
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
	private function useServicesTailCoreB(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	private function useDatabase(Connection $database): void
	{
		$this->useServicesTailCoreB(['database' => $database]);
	}

	private function database(bool $tableExists, ?Select $select = null): Connection
	{
		$schema = $this->createMock(Schema::class);
		$schema->method('tableExists')->willReturn($tableExists);
		$database = $this->createMock(Connection::class);
		$database->method('schema')->willReturn($schema);
		if ($select !== null) {
			$database->method('select')->willReturn($select);
		}
		return $database;
	}

	protected function tearDownTailFile(): void
	{
		if ($this->tempRoot !== '') {
			@unlink($this->tempRoot . '/config/install/image.style.anachron_tail.yml');
			@rmdir($this->tempRoot . '/config/install');
			@rmdir($this->tempRoot . '/config');
			@rmdir($this->tempRoot);
		}
	}
}

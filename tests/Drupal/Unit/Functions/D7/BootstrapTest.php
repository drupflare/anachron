<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Composer\Autoload\ClassLoader;
use Drupal;
use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Path\CurrentPathStack;
use Drupal\Core\Plugin\CachedDiscoveryClearerInterface;
use Drupal\Core\Routing\RouteBuilderInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Theme\Registry;
use Drupal\user\UserInterface;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use ArrayObject;
use Countable;
use Drupal\Core\Entity\EntityChangedTrait;

final class BootstrapTest extends TestCase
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

	private function request(
		array $query = [],
		array $post = [],
		array $cookies = [],
		array $server = [],
	): void {
		$this->request = new Request(
			$query,
			$post,
			[],
			$cookies,
			[],
			$server + ['REQUEST_METHOD' => 'GET'],
		);
	}

	public function testRegistryCheckCodeFindsClassesInterfacesAndTraits(): void
	{
		$this->assertTrue(_registry_check_code('class', ArrayObject::class));
		$this->assertTrue(_registry_check_code('interface', Countable::class));
		$this->assertTrue(_registry_check_code('trait', EntityChangedTrait::class));
		$this->assertFalse(_registry_check_code('class', 'No\\Such\\Class'));
		$this->assertFalse(_registry_check_code('trait', 'No\\Such\\Trait'));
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

	private function account(
		int $uid,
		array $permissions = [],
		bool $anonymous = false,
		bool $active = true,
	): UserInterface {
		$account = $this->createMock(UserInterface::class);
		$account->method('id')->willReturn($uid);
		$account->method('isAnonymous')->willReturn($anonymous);
		$account->method('isActive')->willReturn($active);
		$account
			->method('hasPermission')
			->willReturnCallback(fn($p) => in_array($p, $permissions, true));
		return $account;
	}

	private function languageManager(array $languages): object
	{
		return new class ($languages) {
			public function __construct(private array $languages) {}

			public function getLanguages($flags = null)
			{
				return $this->languages;
			}
		};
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

	public function testCheckPlainOfNullIsAnEmptyString(): void
	{
		$this->assertSame('', check_plain(null));
		$this->assertSame('1', check_plain(1));
	}

	public function testDrupalPlaceholderEscapesText(): void
	{
		$this->assertSame(
			'<em class="placeholder">&lt;b&gt;x&lt;/b&gt;</em>',
			drupal_placeholder('<b>x</b>'),
		);
	}

	public function testDrupalRandomBytesReturnsRequestedLength(): void
	{
		$this->assertSame(16, strlen(drupal_random_bytes(16)));
		$this->assertSame('', drupal_random_bytes(0));
	}

	public function testDrupalArrayMergeDeepMergesStringKeysRecursively(): void
	{
		$this->assertSame(
			['a' => ['x' => 1, 'y' => 2], 'b' => 3],
			drupal_array_merge_deep(['a' => ['x' => 1]], ['a' => ['y' => 2], 'b' => 3]),
		);
	}

	public function testDrupalInstallationAttemptedIsFalseOutsideTheInstaller(): void
	{
		$this->assertFalse(drupal_installation_attempted());
	}

	public function testRequestPathDropsTheLeadingSlash(): void
	{
		$path = $this->createMock(CurrentPathStack::class);
		$path->method('getPath')->willReturnOnConsecutiveCalls('/node/1', '/');
		$this->useServices(['path.current' => $path]);

		$this->assertSame('node/1', request_path());
		$this->assertSame('', request_path());
	}

	public function testDrupalLoadIncludesModulesThroughTheModuleHandler(): void
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->method('moduleExists')->with('d7core_probe')->willReturn(true);
		$handler->expects($this->once())->method('load')->with('d7core_probe');
		$this->useServices(['module_handler' => $handler]);

		$this->assertTrue(drupal_load('module', 'd7core_probe'));
		$this->assertTrue(drupal_load('module', 'd7core_probe'));
	}

	public function testDrupalLoadReturnsFalseForThemeEngines(): void
	{
		$this->assertFalse(drupal_load('theme_engine', 'phptemplate'));
	}

	public function testDrupalAddHttpHeaderStoresAndAppendsValues(): void
	{
		drupal_add_http_header('X-Foo', 'a');
		drupal_add_http_header('x-foo', 'b', true);

		$this->assertSame('a,b', drupal_get_http_header('X-Foo'));
		$this->assertNull(drupal_get_http_header('X-Missing'));

		drupal_add_http_header('X-Foo', false);
		$this->assertFalse(drupal_get_http_header('X-Foo'));
	}

	public function testDrupalSendHeadersOnlyAddsHeadersNotAlreadySet(): void
	{
		drupal_add_http_header('Cache-Control', 'no-cache');
		drupal_send_headers(['Cache-Control' => 'max-age=0', 'X-Frame-Options' => 'SAMEORIGIN']);

		$this->assertSame('no-cache', drupal_get_http_header('Cache-Control'));
		$this->assertSame('SAMEORIGIN', drupal_get_http_header('X-Frame-Options'));
	}

	public function testResponseSubscriberAppliesStoredHeadersAndStatus(): void
	{
		drupal_add_http_header('Status', '404');
		drupal_add_http_header('X-Foo', 'bar');
		$response = new Response();
		$event = new ResponseEvent(
			$this->createMock(HttpKernelInterface::class),
			new Request(),
			HttpKernelInterface::MAIN_REQUEST,
			$response,
		);

		(new LegacyResponseHeaders())->onResponse($event);

		$this->assertSame(404, $response->getStatusCode());
		$this->assertSame('bar', $response->headers->get('X-Foo'));
	}

	public function testDrupalPageIsCacheableTriggersTheKillSwitchWhenDisabled(): void
	{
		$killSwitch = $this->createMock(KillSwitch::class);
		$killSwitch->expects($this->once())->method('trigger');
		$this->useServices(['page_cache_kill_switch' => $killSwitch]);

		$this->assertFalse(drupal_page_is_cacheable(false));
	}

	public function testRegistryRebuildResetsThemeRegistryPluginCachesAndRouter(): void
	{
		$registry = $this->createMock(Registry::class);
		$registry->expects($this->once())->method('reset');
		$clearer = $this->createMock(CachedDiscoveryClearerInterface::class);
		$clearer->expects($this->once())->method('clearCachedDefinitions');
		$router = $this->createMock(RouteBuilderInterface::class);
		$router->expects($this->once())->method('rebuild');
		$this->useServices([
			'theme.registry' => $registry,
			'plugin.cache_clearer' => $clearer,
			'router.builder' => $router,
		]);

		registry_rebuild();
	}

	public function testDrupalRandomKeyIsUrlSafeBase64OfRequestedBytes(): void
	{
		$key = drupal_random_key(32);
		self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $key);
	}

	public function testDrupalGetUserTimezoneFallsBackToSiteDefaultForAnonymous(): void
	{
		$this->container(['current_user' => $this->account(0, [], true)]);
		self::assertSame(date_default_timezone_get(), drupal_get_user_timezone());
	}

	public function testDrupalMultilingualIsTrueOnlyWithTwoOrMoreLanguages(): void
	{
		$this->container(['language_manager' => $this->languageManager(['en' => 'en'])]);
		self::assertFalse(drupal_multilingual());

		$this->container([
			'language_manager' => $this->languageManager(['en' => 'en', 'fr' => 'fr']),
		]);
		self::assertTrue(drupal_multilingual());
	}

	public function testTimerReadReturnsStoppedTimeAndRunningElapsed(): void
	{
		$GLOBALS['timers'] = ['stopped' => ['time' => 12.5]];
		self::assertSame(12.5, timer_read('stopped'));

		$GLOBALS['timers'] = ['running' => ['start' => microtime(true) - 0.5, 'time' => 1.0]];
		self::assertGreaterThan(400.0, timer_read('running'));
	}

	public function testIpAddressReturnsRemoteAddrWithoutReverseProxy(): void
	{
		$this->request(server: ['REMOTE_ADDR' => '192.0.2.7']);
		$this->container([]);
		self::assertSame('192.0.2.7', ip_address());
	}

	public function testDrupalPageGetCacheIsEmptyOnTheCli(): void
	{
		self::assertNull(drupal_page_get_cache());
		self::assertFalse(drupal_page_get_cache(true));
	}

	public function testDrupalServePageFromCachePrintsBody(): void
	{
		$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
		$cache = (object) [
			'created' => 1700000000,
			'data' => ['headers' => [], 'body' => '<p>hi</p>'],
		];
		$this->expectOutputString('<p>hi</p>');
		drupal_serve_page_from_cache($cache);
	}

	public function testDrupalServePageFromCacheSends304WithoutBody(): void
	{
		$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
		$_SERVER['HTTP_IF_NONE_MATCH'] = '"1700000000-0"';
		$_SERVER['HTTP_IF_MODIFIED_SINCE'] = gmdate('D, d M Y H:i:s', 1700000000) . ' GMT';
		$cache = (object) [
			'created' => 1700000000,
			'data' => ['headers' => [], 'body' => '<p>hi</p>'],
		];
		$this->expectOutputString('');
		drupal_serve_page_from_cache($cache);
	}

	public function testTimerStartAndStopAccumulateCountAndTime(): void
	{
		global $timers;
		unset($timers['tail_b']);

		timer_start('tail_b');
		$first = timer_stop('tail_b');
		timer_start('tail_b');
		$second = timer_stop('tail_b');

		$this->assertSame(2, $second['count']);
		$this->assertGreaterThanOrEqual($first['time'], $second['time']);
		$this->assertArrayNotHasKey('start', $second);
		unset($timers['tail_b']);
	}

	public function testTimerStopReturnsNullForAnUnknownTimer(): void
	{
		$this->assertNull(timer_stop('tail_b_never_started'));
	}

	public function testDrupalValidateUtf8AcceptsUtf8AndRejectsBrokenBytes(): void
	{
		$this->assertTrue(drupal_validate_utf8(''));
		$this->assertTrue(drupal_validate_utf8("caf\u{e9}"));
		$this->assertFalse(drupal_validate_utf8("\xC3\x28"));
	}

	public function testDrupalHmacBase64IsUrlSafeAndUnpadded(): void
	{
		$hmac = drupal_hmac_base64('data', 'key');

		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $hmac);
		$this->assertSame(
			strtr(base64_encode(hash_hmac('sha256', 'data', 'key', true)), [
				'+' => '-',
				'/' => '_',
				'=' => '',
			]),
			$hmac,
		);
	}

	public function testDrupalGetHashSaltFallsBackToTheDatabaseOptions(): void
	{
		$database = $this->createMock(Connection::class);
		$database->method('getConnectionOptions')->willReturn(['driver' => 'sqlite']);
		$this->useServicesKeyed(['database' => $database]);
		$loader = $this->createMock(ClassLoader::class);
		Settings::initialize(dirname(__DIR__, 5), 'sites/default', $loader);

		$this->assertSame(
			hash('sha256', serialize(['driver' => 'sqlite'])),
			drupal_get_hash_salt(),
		);
	}

	public function testDrupalBootstrapIsANoOp(): void
	{
		$this->assertNull(drupal_bootstrap(null));
	}

	public function testRegistryUpdateRebuildsTheRegistry(): void
	{
		$registry = $this->createMock(Registry::class);
		$registry->expects($this->once())->method('reset');
		$router = $this->createMock(RouteBuilderInterface::class);
		$router->expects($this->once())->method('rebuild');
		$this->useServicesKeyed([
			'theme.registry' => $registry,
			'plugin.cache_clearer' => $this->createMock(CachedDiscoveryClearerInterface::class),
			'router.builder' => $router,
		]);

		registry_update();
	}

	public function testTheAutoloadFunctionsLoadFromTheRegistryAndAnswerNothing(): void
	{
		$dir = sys_get_temp_dir() . '/anachron-d7-autoload-' . bin2hex(random_bytes(4));
		mkdir($dir);
		file_put_contents(
			"$dir/types.inc",
			"<?php\nclass AnachronD7AutoloadClass {}\ninterface AnachronD7AutoloadInterface {}\ntrait AnachronD7AutoloadTrait {}\n",
		);
		$container = new \Drupal\Core\DependencyInjection\ContainerBuilder();
		$container->setParameter('files_autoload_registry', [
			'AnachronD7AutoloadClass' => "$dir/types.inc",
			'AnachronD7AutoloadInterface' => "$dir/types.inc",
			'AnachronD7AutoloadTrait' => "$dir/types.inc",
		]);
		Drupal::setContainer($container);

		$this->assertNull(drupal_autoload_class('AnachronD7AutoloadClass'));
		$this->assertTrue(class_exists('AnachronD7AutoloadClass', false));
		$this->assertNull(drupal_autoload_interface('AnachronD7AutoloadInterface'));
		$this->assertTrue(interface_exists('AnachronD7AutoloadInterface', false));
		$this->assertNull(drupal_autoload_trait('AnachronD7AutoloadTrait'));
		$this->assertTrue(trait_exists('AnachronD7AutoloadTrait', false));
		$this->assertNull(drupal_autoload_class('AnachronD7NoSuchClass'));

		unlink("$dir/types.inc");
		rmdir($dir);
	}

	public function testLanguageTypesReadsVariableDefault(): void
	{
		$state = $this->createMock(StateInterface::class);
		$state->method('get')->willReturnCallback(fn($key, $default) => $default);
		$this->useServices(['state' => $state]);

		$this->assertSame(['language', 'language_content', 'language_url'], language_types());
	}
}

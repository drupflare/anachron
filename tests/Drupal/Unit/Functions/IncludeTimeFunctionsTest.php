<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions;

use Drupal\Core\DrupalKernel;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class IncludeTimeFunctionsTest extends TestCase
{
	private string $fixture = '';

	protected function setUp(): void
	{
		\Drupal::unsetContainer();
		$root = dirname((string) (new \ReflectionClass(DrupalKernel::class))->getFileName(), 5);
		$this->fixture = $root . '/anachron-fixture-' . bin2hex(random_bytes(4));
		mkdir($this->fixture . '/fixmod', 0777, true);
	}

	protected function tearDown(): void
	{
		\Drupal::unsetContainer();
		foreach (glob($this->fixture . '/fixmod/*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($this->fixture . '/fixmod');
		rmdir($this->fixture);
		unset($GLOBALS['fixmod_path'], $GLOBALS['fixmod_include'], $GLOBALS['fixmod_helper']);
	}

	public function testAModuleFileCanAskForItsPathAndIncludeAnotherFileWhileItIsBeingIncluded(): void
	{
		file_put_contents(
			$this->fixture . '/fixmod/fixmod.helpers.inc',
			"<?php\n\$GLOBALS['fixmod_helper'] = true;\n",
		);
		file_put_contents(
			$this->fixture . '/fixmod/fixmod.module',
			"<?php\n" .
				"\$GLOBALS['fixmod_path'] = drupal_get_path('module', 'fixmod');\n" .
				"\$GLOBALS['fixmod_include'] = module_load_include('inc', 'fixmod', 'fixmod.helpers');\n",
		);

		self::assertFalse(\Drupal::hasContainer());
		require $this->fixture . '/fixmod/fixmod.module';

		self::assertSame(basename($this->fixture) . '/fixmod', $GLOBALS['fixmod_path']);
		self::assertSame(
			dirname((string) $GLOBALS['fixmod_include']),
			dirname($this->fixture . '/fixmod/fixmod.module'),
		);
		self::assertTrue($GLOBALS['fixmod_helper']);
	}

	public function testAModuleCanLoadItsInstallFileWhileItIsBeingIncluded(): void
	{
		file_put_contents(
			$this->fixture . '/fixmod/fixmod.install',
			"<?php\n\$GLOBALS['fixmod_helper'] = 'installed';\n",
		);
		file_put_contents(
			$this->fixture . '/fixmod/fixmod.module',
			"<?php\n\$GLOBALS['fixmod_include'] = module_load_install('fixmod');\n",
		);

		require $this->fixture . '/fixmod/fixmod.module';

		self::assertSame('installed', $GLOBALS['fixmod_helper']);
		self::assertStringEndsWith('/fixmod/fixmod.install', (string) $GLOBALS['fixmod_include']);
	}

	public function testAnIncludeResolvesAgainstTheDocrootWhenCoreSitsElsewhere(): void
	{
		$docroot = sys_get_temp_dir() . '/anachron-docroot-' . bin2hex(random_bytes(4));
		mkdir($docroot . '/modules/fixmod', 0777, true);
		file_put_contents($docroot . '/modules/fixmod/fixmod.install', "<?php\n");
		$list = $this->createMock(ModuleExtensionList::class);
		$list->method('getPath')->willReturn('modules/fixmod');
		$container = new ContainerBuilder();
		$container->setParameter('app.root', $docroot);
		$container->set('extension.list.module', $list);
		\Drupal::setContainer($container);

		try {
			self::assertSame(
				$docroot . '/modules/fixmod/fixmod.install',
				module_load_include('install', 'fixmod'),
			);
		} finally {
			unlink($docroot . '/modules/fixmod/fixmod.install');
			rmdir($docroot . '/modules/fixmod');
			rmdir($docroot . '/modules');
			rmdir($docroot);
		}
	}

	public function testWithoutAContainerOrAnIncludingFileThePathStillFailsLoudly(): void
	{
		$this->expectException(\Throwable::class);
		drupal_get_path('module', 'no_such_module_anywhere');
	}

	public function testTheDrupalSevenPathOfNoNameIsEmpty(): void
	{
		self::assertSame('', drupal_get_path('theme', null));
		self::assertSame('', drupal_html_class(null));
		self::assertSame('fallback', variable_get('anything', 'fallback'));
		self::assertSame('', drupal_encode_path(null));
	}

	public function testTheRequestTimeComesFromTheRequestWhenAContainerExists(): void
	{
		$time = $this->createMock(TimeInterface::class);
		$time->method('getRequestTime')->willReturn(1234);
		$container = new ContainerBuilder();
		$container->set('datetime.time', $time);
		\Drupal::setContainer($container);

		self::assertSame(1234, anachron_request_time());
	}

	public function testTheNodeNewLimitIsThirtyDaysBeforeTheRequestTime(): void
	{
		$time = $this->createMock(TimeInterface::class);
		$time->method('getRequestTime')->willReturn(1234);
		$container = new ContainerBuilder();
		$container->set('datetime.time', $time);
		\Drupal::setContainer($container);

		self::assertSame(1234 - 30 * 24 * 60 * 60, anachron_node_new_limit());
	}

	public function testTheRequestTimeNeedsNoContainerWhileAModuleFileIsIncluded(): void
	{
		$server = $_SERVER['REQUEST_TIME'] ?? null;
		$_SERVER['REQUEST_TIME'] = 4321;
		try {
			self::assertFalse(\Drupal::hasContainer());
			self::assertSame(4321, anachron_request_time());
			unset($_SERVER['REQUEST_TIME']);
			self::assertEqualsWithDelta(time(), anachron_request_time(), 2);
		} finally {
			if ($server !== null) {
				$_SERVER['REQUEST_TIME'] = $server;
			}
		}
	}

	public function testTheInstalledProfileIsTheContainerParameterOrStandard(): void
	{
		$container = new ContainerBuilder();
		$container->setParameter('install_profile', 'panopoly');
		\Drupal::setContainer($container);
		self::assertSame('panopoly', drupal_get_profile());

		$container->setParameter('install_profile', '');
		self::assertSame('standard', drupal_get_profile());
	}

	public function testTheSchemaOfAModuleComesFromItsHookSchema(): void
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->expects($this->atLeastOnce())->method('loadInclude')->with('m', 'install');
		$handler
			->method('invoke')
			->with('m', 'schema')
			->willReturn(['a' => ['fields' => []], 'b' => ['fields' => ['x' => []]]]);
		$container = new ContainerBuilder();
		$container->set('module_handler', $handler);
		\Drupal::setContainer($container);

		self::assertSame(['fields' => ['x' => []]], drupal_get_schema_unprocessed('m', 'b'));
		self::assertSame([], drupal_get_schema_unprocessed('m', 'missing'));
	}

	public function testTheSystemCacheTableComesFromTheDatabaseCacheBackend(): void
	{
		$backend = new class {
			public function schemaDefinition(): array
			{
				return ['description' => 'cache table'];
			}
		};
		$factory = new class ($backend) {
			public function __construct(private object $backend) {}

			public function get(string $bin): object
			{
				return $this->backend;
			}
		};
		$container = new ContainerBuilder();
		$container->set('cache.backend.database', $factory);
		\Drupal::setContainer($container);

		self::assertSame(
			['description' => 'cache table'],
			drupal_get_schema_unprocessed('system', 'cache'),
		);
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupal\Component\FileCache\FileCacheFactory;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ExtensionDiscovery;
use Drupal\Core\Extension\InfoParserInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ProfileExtensionList;
use Drupal\Core\State\StateInterface;
use Drupflare\Anachron\Drupal\Extension\DeliveredModules;
use Drupflare\Anachron\Drupal\Extension\LegacyExtensionDiscovery;
use Drupflare\Anachron\Drupal\Extension\LegacyModuleExtensionList;
use PHPUnit\Framework\TestCase;

final class DeliveredModulesTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/anachron-delivered-' . bin2hex(random_bytes(4));
		foreach (
			['modules/contrib/ctools', 'modules/custom/ctools', 'modules/contrib/solo']
			as $dir
		) {
			mkdir("$this->root/$dir", 0777, true);
			$name = basename($dir);
			file_put_contents("$this->root/$dir/$name.info.yml", "name: $name\ntype: module\n");
		}
	}

	protected function tearDown(): void
	{
		foreach (glob("$this->root/modules/*/*/*") ?: [] as $file) {
			unlink($file);
		}
		foreach (glob("$this->root/modules/*/*") ?: [] as $directory) {
			rmdir($directory);
		}
		foreach (glob("$this->root/modules/*") ?: [] as $directory) {
			rmdir($directory);
		}
		rmdir("$this->root/modules");
		rmdir($this->root);
	}

	public function testAModuleDeliveredAfterAScanShowsUpOnceTheListingIsForgotten(): void
	{
		FileCacheFactory::setPrefix($this->root);
		self::assertTrue(DeliveredModules::refresh($this->root));
		self::assertFalse(DeliveredModules::refresh($this->root));
		(new ExtensionDiscovery($this->root, false))->scan('module');

		mkdir("$this->root/modules/custom/late", 0777, true);
		file_put_contents(
			"$this->root/modules/custom/late/late.info.yml",
			"name: late\ntype: module\n",
		);

		$scan = fn() => (new ExtensionDiscovery($this->root, false))->scan('module');
		self::assertArrayNotHasKey('late', $scan());
		self::assertTrue(DeliveredModules::refresh($this->root));
		LegacyExtensionDiscovery::forget($this->root);
		self::assertArrayHasKey('late', $scan());
	}

	public function testADeliveredCopyBeatsThePackCopy(): void
	{
		self::assertSame(
			'modules/custom/ctools/ctools.info.yml',
			DeliveredModules::twin($this->root, 'ctools', 'modules/contrib/ctools/ctools.info.yml'),
		);
	}

	public function testAPackModuleWithoutADeliveredCopyKeepsItsPath(): void
	{
		self::assertNull(
			DeliveredModules::twin($this->root, 'solo', 'modules/contrib/solo/solo.info.yml'),
		);
	}

	public function testALookupDoesNotTouchTheFileSystemAgainUntilRefreshed(): void
	{
		self::assertNull(
			DeliveredModules::twin($this->root, 'solo', 'modules/contrib/solo/solo.info.yml'),
		);
		mkdir("$this->root/modules/custom/solo", 0777, true);
		file_put_contents("$this->root/modules/custom/solo/solo.info.yml", "name: solo\n");

		self::assertNull(
			DeliveredModules::twin($this->root, 'solo', 'modules/contrib/solo/solo.info.yml'),
		);
		DeliveredModules::refresh($this->root);
		self::assertSame(
			'modules/custom/solo/solo.info.yml',
			DeliveredModules::twin($this->root, 'solo', 'modules/contrib/solo/solo.info.yml'),
		);
	}

	public function testAPathOutsideThePackIsKept(): void
	{
		self::assertNull(
			DeliveredModules::twin($this->root, 'ctools', 'core/modules/ctools/ctools.info.yml'),
		);
		self::assertNull(
			DeliveredModules::twin($this->root, 'ctools', 'modules/custom/ctools/ctools.info.yml'),
		);
	}

	public function testPreferChangesOnlyTheModulesWithADeliveredCopy(): void
	{
		$modules = [
			'ctools' => [
				'type' => 'module',
				'pathname' => 'modules/contrib/ctools/ctools.info.yml',
				'filename' => 'ctools.module',
			],
			'solo' => [
				'type' => 'module',
				'pathname' => 'modules/contrib/solo/solo.info.yml',
				'filename' => 'solo.module',
			],
		];

		$preferred = DeliveredModules::prefer($modules, $this->root);

		self::assertSame('modules/custom/ctools/ctools.info.yml', $preferred['ctools']['pathname']);
		self::assertSame('ctools.module', $preferred['ctools']['filename']);
		self::assertSame($modules['solo'], $preferred['solo']);
	}

	public function testTheListSwapsAScannedPackCopyForTheDeliveredOne(): void
	{
		$list = $this->list();

		$scan = new \ReflectionMethod($list, 'doScanExtensions');
		$extensions = $scan->invoke($list);

		self::assertSame(
			'modules/custom/ctools/ctools.info.yml',
			$extensions['ctools']->getPathname(),
		);
		self::assertSame('modules/contrib/solo/solo.info.yml', $extensions['solo']->getPathname());
	}

	public function testTheListOverridesAStoredPackPath(): void
	{
		$list = $this->list();
		$list->setPathname('ctools', 'modules/contrib/ctools/ctools.info.yml');
		$list->setPathname('solo', 'modules/contrib/solo/solo.info.yml');

		self::assertSame('modules/custom/ctools', $list->getPath('ctools'));
		self::assertSame('modules/contrib/solo', $list->getPath('solo'));
	}

	public function testALookupMadeWhileTheListIsBeingBuiltDoesNotRebuildIt(): void
	{
		$handler = $this->createStub(ModuleHandlerInterface::class);
		$handler->method('buildModuleDependencies')->willReturnArgument(0);
		$list = $this->list($handler);
		$alters = 0;
		$handler->method('alter')->willReturnCallback(function () use ($list, &$alters): void {
			if (++$alters > 3) {
				throw new \RuntimeException('the list was rebuilt inside its own build');
			}
			$list->getPath('solo');
		});

		self::assertSame('modules/contrib/solo', $list->getPath('solo'));
	}

	private function list(?ModuleHandlerInterface $handler = null): LegacyModuleExtensionList
	{
		$discovery = $this->createStub(ExtensionDiscovery::class);
		$discovery->method('scan')->willReturn([
			'ctools' => $this->scanned('ctools'),
			'solo' => $this->scanned('solo'),
		]);
		return new class (
			$this->root,
			'module',
			$this->createStub(CacheBackendInterface::class),
			$this->createStub(InfoParserInterface::class),
			$handler ?? $this->createStub(ModuleHandlerInterface::class),
			$this->createStub(StateInterface::class),
			$this->configFactory(),
			$this->createStub(ProfileExtensionList::class),
			null,
			[],
			$discovery,
		) extends LegacyModuleExtensionList {
			public function __construct(
				$root,
				$type,
				$cache,
				$infoParser,
				$moduleHandler,
				$state,
				$config,
				$profiles,
				$installProfile,
				array $containerModules,
				private readonly ExtensionDiscovery $fake,
			) {
				parent::__construct(
					$root,
					$type,
					$cache,
					$infoParser,
					$moduleHandler,
					$state,
					$config,
					$profiles,
					$installProfile,
					$containerModules,
				);
			}

			protected function getExtensionDiscovery()
			{
				return $this->fake;
			}
		};
	}

	private function configFactory(): ConfigFactoryInterface
	{
		$config = $this->createStub(Config::class);
		$config->method('get')->willReturn([]);
		$factory = $this->createStub(ConfigFactoryInterface::class);
		$factory->method('get')->willReturn($config);
		return $factory;
	}

	private function scanned(string $name): Extension
	{
		$extension = new Extension(
			$this->root,
			'module',
			"modules/contrib/$name/$name.info.yml",
			"$name.module",
		);
		$extension->subpath = "modules/contrib/$name";
		$extension->origin = '';
		return $extension;
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupal;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupflare\Anachron\Drupal\Extension\LegacyPsr0Autoloader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class LegacyPsr0AutoloaderTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/anachron-psr0-test-' . bin2hex(random_bytes(4));
		$this->write(
			'modules/psrzero/lib/Drupal/psrzero/Thing.php',
			"<?php\nnamespace Drupal\\psrzero;\nclass Thing {}\n",
		);
		$this->write(
			'modules/psrdisabled/lib/Drupal/psrdisabled/Other.php',
			"<?php\nnamespace Drupal\\psrdisabled;\nclass Other {}\n",
		);
		LegacyPsr0Autoloader::register();
	}

	protected function tearDown(): void
	{
		Drupal::unsetContainer();
		$this->removeTree($this->root);
	}

	public function testALegacyClassUnderAnEnabledModuleLoads(): void
	{
		$this->useModules(['psrzero']);

		self::assertTrue(class_exists('Drupal\\psrzero\\Thing'));
	}

	public function testAClassUnderADisabledModuleDoesNotLoad(): void
	{
		$this->useModules(['psrzero']);

		self::assertFalse(class_exists('Drupal\\psrdisabled\\Other'));
	}

	public function testAMissingFileDoesNotFatal(): void
	{
		$this->useModules(['psrzero']);

		self::assertFalse(class_exists('Drupal\\psrzero\\Missing'));
	}

	/**
	 * @param list<string> $enabled
	 */
	private function useModules(array $enabled): void
	{
		$extension = $this->createMock(Extension::class);
		$extension->method('getPath')->willReturn('modules/psrzero');
		$modules = $this->createMock(ModuleHandlerInterface::class);
		$modules
			->method('moduleExists')
			->willReturnCallback(fn($module) => in_array($module, $enabled, true));
		$modules->method('getModule')->willReturn($extension);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with('module_handler')->willReturn($modules);
		$container->method('getParameter')->with('app.root')->willReturn($this->root);
		Drupal::setContainer($container);
	}

	private function write(string $relative, string $contents): void
	{
		$path = $this->root . '/' . $relative;
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0777, true);
		}
		file_put_contents($path, $contents);
	}

	private function removeTree(string $dir): void
	{
		foreach (scandir($dir) as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$path = $dir . '/' . $entry;
			if (is_dir($path)) {
				$this->removeTree($path);
			} else {
				unlink($path);
			}
		}
		rmdir($dir);
	}
}

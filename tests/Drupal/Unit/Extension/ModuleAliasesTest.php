<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\ModuleAliases;
use Drupflare\Anachron\Drupal\Switches;
use PHPUnit\Framework\TestCase;

final class ModuleAliasesTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$base = sys_get_temp_dir() . '/anachron-alias-test-' . bin2hex(random_bytes(4));
		mkdir($base);
		$this->dir = (string) realpath($base);
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['conf'][Switches::RENAME_CORE_COLLISIONS]);
		foreach (glob($this->dir . '/*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($this->dir);
	}

	public function testTheNameIsKeptWhileTheSwitchIsOff(): void
	{
		self::assertSame('views', ModuleAliases::resolve('views'));
	}

	public function testEachCoreNameResolvesToItsAliasWhenTheSwitchIsOn(): void
	{
		$this->enable();
		self::assertSame('anachron_views', ModuleAliases::resolve('views'));
		self::assertSame('anachron_views_ui', ModuleAliases::resolve('views_ui'));
		self::assertSame('anachron_media', ModuleAliases::resolve('media'));
		self::assertSame('anachron_link', ModuleAliases::resolve('link'));
	}

	public function testAnUnaliasedOrAlreadyResolvedNameIsKept(): void
	{
		$this->enable();
		self::assertSame('ctools', ModuleAliases::resolve('ctools'));
		self::assertSame('anachron_views', ModuleAliases::resolve('anachron_views'));
	}

	public function testAKeptImplementationDeclaredInTheModuleIsFound(): void
	{
		$module = $this->write(
			'anachron_lane6fixture.module',
			"<?php\nfunction lane6fixture_theme() {}\n",
		);
		require_once $module;
		self::assertSame(
			'lane6fixture_theme',
			ModuleAliases::keptImplementation('lane6fixture', 'theme', $this->dir),
		);
	}

	public function testAKeptImplementationOutsideTheModuleDirectoryIsNotCalled(): void
	{
		$module = $this->write(
			'anachron_lane6outside.module',
			"<?php\nfunction lane6outside_theme() {}\n",
		);
		require_once $module;
		self::assertNull(
			ModuleAliases::keptImplementation('lane6outside', 'theme', $this->dir . '-elsewhere'),
		);
	}

	public function testAnInternalFunctionOfTheSameNameIsNotCalled(): void
	{
		self::assertNull(ModuleAliases::keptImplementation('str', 'pad', $this->dir));
	}

	public function testAMissingFunctionGivesNull(): void
	{
		self::assertNull(ModuleAliases::keptImplementation('lane6missing', 'theme', $this->dir));
	}

	private function enable(): void
	{
		$GLOBALS['conf'][Switches::RENAME_CORE_COLLISIONS] = true;
	}

	private function write(string $name, string $source): string
	{
		$path = $this->dir . '/' . $name;
		file_put_contents($path, $source);
		return $path;
	}
}

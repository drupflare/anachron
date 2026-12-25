<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\BuildModules;
use Drupflare\Anachron\Drupal\Extension\ModuleAliases;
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
		BuildModules::reset();
		foreach (glob($this->dir . '/*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($this->dir);
	}

	public function testTheNameIsKeptWhenTheCoreModuleIsEnabledButTheAliasIsNot(): void
	{
		BuildModules::record(['views' => []]);
		self::assertSame('views', ModuleAliases::resolve('views'));
		self::assertFalse(ModuleAliases::enabled());
	}

	public function testEachCoreNameResolvesToItsAliasWhenTheAliasIsInstalled(): void
	{
		$this->enable();
		self::assertSame('anachron_views', ModuleAliases::resolve('views'));
		self::assertSame('anachron_views_ui', ModuleAliases::resolve('views_ui'));
		self::assertSame('anachron_media', ModuleAliases::resolve('media'));
		self::assertSame('anachron_link', ModuleAliases::resolve('link'));
		self::assertSame('anachron_migrate', ModuleAliases::resolve('migrate'));
	}

	public function testAnUnaliasedOrAlreadyResolvedNameIsKept(): void
	{
		$this->enable();
		self::assertSame('ctools', ModuleAliases::resolve('ctools'));
		self::assertSame('anachron_views', ModuleAliases::resolve('anachron_views'));
	}

	public function testARenamedFunctionIsFoundUnderTheAliasWhileTheAliasIsInstalled(): void
	{
		$module = $this->write(
			'anachron_views_ui_lane8.module',
			"<?php\nfunction anachron_views_ui_lane8_cache_load() {}\n",
		);
		require_once $module;
		$this->enable();
		self::assertSame(
			'anachron_views_ui_lane8_cache_load',
			ModuleAliases::renamedFunction('views_ui_lane8_cache_load'),
		);
		self::assertNull(ModuleAliases::renamedFunction('views_ui_lane8_missing'));
		self::assertNull(ModuleAliases::renamedFunction('lane8_cache_load'));
	}

	public function testARenamedFunctionIsNotLookedUpWhileTheAliasIsNotInstalled(): void
	{
		$module = $this->write(
			'anachron_views_ui_lane9.module',
			"<?php\nfunction anachron_views_ui_lane9_cache_load() {}\n",
		);
		require_once $module;
		self::assertNull(ModuleAliases::renamedFunction('views_ui_lane9_cache_load'));
	}

	public function testAnAliasedImplementationIsFoundUnderItsAliasWhenCoreListsItForAPrefixModule(): void
	{
		$module = $this->write(
			'anachron_lane7_ui.module',
			"<?php\nfunction anachron_lane7_ui_menu() {}\n",
		);
		require_once $module;
		self::assertNull(ModuleAliases::keptImplementation('lane7', 'menu', $this->dir));
		self::assertSame(
			'anachron_lane7_ui_menu',
			ModuleAliases::aliasedImplementation('lane7', 'anachron_lane7_ui', 'menu', $this->dir),
		);
		self::assertNull(
			ModuleAliases::aliasedImplementation('lane7', 'anachron_lane7_ui', 'theme', $this->dir),
		);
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
		BuildModules::record(array_fill_keys(array_values(ModuleAliases::TABLE), []));
	}

	private function write(string $name, string $source): string
	{
		$path = $this->dir . '/' . $name;
		file_put_contents($path, $source);
		return $path;
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration;

use Drupflare\Anachron\Drupal\Switches;

final class ModuleAliasTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['anachron_link'];
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['conf'][Switches::RENAME_CORE_COLLISIONS]);
		parent::tearDown();
	}

	public function testAnAliasedModuleIsReachedByItsDrupalSevenName(): void
	{
		$this->enableModules(['anachron_link']);
		$GLOBALS['conf'][Switches::RENAME_CORE_COLLISIONS] = true;

		self::assertTrue(module_hook('link', 'alias_probe'));
		self::assertSame('probed', module_invoke('link', 'alias_probe'));
	}

	public function testIncludesAndPathsResolveTheAliasOfAModule(): void
	{
		$this->enableModules(['anachron_link']);
		$GLOBALS['conf'][Switches::RENAME_CORE_COLLISIONS] = true;

		$path = \Drupal::service('extension.list.module')->getPath('anachron_link');

		self::assertSame($path, drupal_get_path('module', 'link'));
		self::assertStringEndsWith(
			'/anachron_link.module',
			(string) module_load_include('module', 'link'),
		);
	}

	public function testPathsKeepTheDrupalSevenNameWhileTheRenameSwitchIsOff(): void
	{
		$this->enableModules(['anachron_link']);

		self::assertStringNotContainsString(
			'anachron_link',
			(string) module_load_include('module', 'link'),
		);
	}

	public function testAnAliasedNameIsNotReachedWhileTheRenameSwitchIsOff(): void
	{
		$this->enableModules(['anachron_link']);

		self::assertFalse(module_hook('link', 'alias_probe'));
	}
}

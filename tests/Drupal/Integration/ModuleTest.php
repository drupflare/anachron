<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration;

use Drupal\Core\Extension\ModuleHandlerInterface;

final class ModuleTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	public function testModuleExists(): void
	{
		self::assertTrue(module_exists('system'));
		self::assertFalse(module_exists('user'));
	}

	public function testModuleHookTellsWhetherOneModuleImplementsAHook(): void
	{
		self::assertTrue(module_hook('system', 'help'));
		self::assertFalse(module_hook('system', 'no_such_hook'));
		self::assertFalse(module_hook('no_such_module', 'help'));
	}

	public function testModuleList(): void
	{
		self::assertSame(
			[
				'sqlite' => 'sqlite',
				'system' => 'system',
			],
			module_list(),
		);
		self::assertSame(
			[
				'sqlite' => 'sqlite',
				'system' => 'system',
			],
			module_list(true, true, true),
		);

		self::assertSame(
			[
				'user' => 'user',
				'system' => 'system',
				'sqlite' => 'sqlite',
			],
			module_list(true, true, false, [
				'user' => ['filename' => 'core/modules/user/user.module'],
				'system' => ['filename' => 'core/modules/system/system.module'],
				'sqlite' => ['filename' => 'core/modules/sqlite/sqlite.module'],
			]),
		);

		$moduleHandler = $this->container->get('module_handler');
		self::assertInstanceOf(ModuleHandlerInterface::class, $moduleHandler);
		self::assertEquals(
			['user', 'system', 'sqlite'],
			array_keys($moduleHandler->getModuleList()),
		);
	}

	public function testModuleDisableUninstallsAnInstalledModuleWithoutItsDependents(): void
	{
		$this->enableModules(['user', 'file', 'filter', 'editor']);
		$this->installSchema('user', ['users_data']);

		self::assertTrue(module_disable(['editor'], false));
		self::assertFalse(module_exists('editor'));
		self::assertTrue(module_exists('filter'));
	}

	public function testModuleDisableRefusesAModuleWithAKeptDependent(): void
	{
		$this->enableModules(['user', 'file', 'filter', 'editor']);
		$this->installSchema('user', ['users_data']);

		self::assertFalse(module_disable(['filter'], false));
		self::assertTrue(module_exists('filter'));
		self::assertTrue(module_exists('editor'));
	}

	public function testModuleDisableAlsoUninstallsDependentsByDefault(): void
	{
		$this->enableModules(['user', 'file', 'filter', 'editor']);
		$this->installSchema('user', ['users_data']);

		self::assertTrue(module_disable(['filter']));
		self::assertFalse(module_exists('filter'));
		self::assertFalse(module_exists('editor'));
	}
}

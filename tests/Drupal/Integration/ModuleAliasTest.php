<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration;

final class ModuleAliasTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['anachron_link'];
	}

	public function testAnAliasedModuleIsReachedByItsDrupalSevenName(): void
	{
		$this->enableModules(['anachron_link']);

		self::assertTrue(module_hook('link', 'alias_probe'));
		self::assertSame('probed', module_invoke('link', 'alias_probe'));
	}

	public function testIncludesAndPathsResolveTheAliasOfAModule(): void
	{
		$this->enableModules(['anachron_link']);

		$path = \Drupal::service('extension.list.module')->getPath('anachron_link');

		self::assertSame($path, drupal_get_path('module', 'link'));
		self::assertStringEndsWith(
			'/anachron_link.module',
			(string) module_load_include('module', 'link'),
		);
	}

	public function testTheInstallerRunsTheKeptSchemaOfARenamedModule(): void
	{
		$this->container->get('module_installer')->install(['anachron_link']);

		self::assertTrue(\Drupal::database()->schema()->tableExists('anachron_link_probe'));
	}

	public function testTheInstallerDoesNotRunTheKeptSchemaForTheCoreModuleOfThatName(): void
	{
		$this->enableModules(['anachron_link']);
		\Drupal::moduleHandler()->loadInclude('anachron_link', 'install');

		self::assertTrue(function_exists('link_schema'));
		$this->container->get('module_installer')->install(['link']);

		self::assertFalse(\Drupal::database()->schema()->tableExists('anachron_link_probe'));
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Theme;

use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class ThemeRegistryAlterTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['theme_registry_example'];
	}

	public function testAModuleCanProcessItsOwnTemplatesDuringTheRegistryAlter(): void
	{
		$this->container->get('theme_installer')->install(['stark']);
		$this->container
			->get('theme.manager')
			->setActiveTheme(
				$this->container->get('theme.initialization')->getActiveThemeByName('stark'),
			);
		$entries = $this->container->get('theme.registry')->get();

		self::assertArrayHasKey('html__registry_example', $entries);
		self::assertStringEndsWith(
			'templates/html--registry-example.tpl.php',
			$entries['html__registry_example']['phptemplate'],
		);
	}
}

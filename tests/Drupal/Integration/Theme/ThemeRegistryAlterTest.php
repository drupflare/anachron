<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Theme;

use Drupflare\Anachron\Drupal\Switches;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class ThemeRegistryAlterTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['theme_registry_example', 'anachron_views_like'];
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['conf'][Switches::RENAME_CORE_COLLISIONS]);
		parent::tearDown();
	}

	public function testARenamedModuleRunsItsPrefixedPreprocessInPlaceOfTheCoreFunction(): void
	{
		$GLOBALS['conf'][Switches::RENAME_CORE_COLLISIONS] = true;
		$functions = $this->preprocessFunctionsOf('demo_view');

		self::assertContains('anachron_template_preprocess_demo_view', $functions);
		self::assertNotContains('template_preprocess_demo_view', $functions);
	}

	public function testTheCoreNamedPreprocessStaysWhenTheRenameSwitchIsOff(): void
	{
		$functions = $this->preprocessFunctionsOf('demo_view');

		self::assertContains('template_preprocess_demo_view', $functions);
		self::assertNotContains('anachron_template_preprocess_demo_view', $functions);
	}

	/**
	 * @return string[]
	 */
	private function preprocessFunctionsOf(string $hook): array
	{
		$this->container->get('theme_installer')->install(['stark']);
		$this->container
			->get('theme.manager')
			->setActiveTheme(
				$this->container->get('theme.initialization')->getActiveThemeByName('stark'),
			);
		$entries = $this->container->get('theme.registry')->get();

		return $entries[$hook]['preprocess functions'] ?? [];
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

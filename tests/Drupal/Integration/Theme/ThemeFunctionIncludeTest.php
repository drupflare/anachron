<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Theme;

use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class ThemeFunctionIncludeTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['theme_function_include_example'];
	}

	public function testAThemeFunctionInAnUnloadedIncludeIsLookedUpWhenTheHookRenders(): void
	{
		$this->container->get('theme_installer')->install(['stark']);
		$this->container
			->get('theme.manager')
			->setActiveTheme(
				$this->container->get('theme.initialization')->getActiveThemeByName('stark'),
			);
		$entry = $this->container->get('theme.registry')->get()['theme_function_include_example'];

		self::assertSame('theme-function', $entry['template']);
		self::assertSame('theme_theme_function_include_example', $entry['retrofit function']);
		self::assertFalse(function_exists('theme_theme_function_include_example'));

		require_once __DIR__ .
			'/../../../fixtures/retrofit/theme_function_include_example/theme_function_include_example.inc';
		$build = ['#theme' => 'theme_function_include_example', '#text' => 'hello'];

		self::assertStringContainsString(
			'<p class="included">hello</p>',
			(string) $this->container->get('renderer')->renderRoot($build),
		);
	}
}

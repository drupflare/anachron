<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Theme;

use Drupflare\Anachron\Drupal\Theme\Registry;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class ThemeRegistryAlterTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user'];

	protected static function getTestModules(): array
	{
		return ['theme_registry_example', 'anachron_views_like', 'anachron_link'];
	}

	public function testARenamedModuleRunsItsPrefixedPreprocessInPlaceOfTheCoreFunction(): void
	{
		$this->enableModules(['anachron_link']);
		$functions = $this->preprocessFunctionsOf('demo_view');

		self::assertContains('anachron_template_preprocess_demo_view', $functions);
		self::assertNotContains('template_preprocess_demo_view', $functions);
	}

	public function testARenamedModuleKeepsItsLegacyNamedThemeHooksAwayFromTheCoreOnes(): void
	{
		$this->enableModules(['anachron_link']);
		$this->preprocessFunctionsOf('demo_view');
		$entries = $this->container->get('theme.registry')->get();

		self::assertArrayHasKey('anachron_views_like_row', $entries);
		self::assertArrayNotHasKey('views_like_row', $entries);
		self::assertArrayHasKey('demo_view', $entries);
	}

	public function testARenamedHookDoesNotRunThePreprocessCoreKeepsUnderTheOldName(): void
	{
		// core's function of the old name is global, so it is declared from a file
		if (!function_exists('template_preprocess_views_like_row')) {
			$file = tempnam(sys_get_temp_dir(), 'anachron-preprocess-');
			file_put_contents($file, '<?php function template_preprocess_views_like_row(&$v) {}');
			require $file;
			unlink($file);
		}
		$this->enableModules(['anachron_link']);

		$functions = $this->preprocessFunctionsOf('anachron_views_like_row');

		self::assertNotContains('template_preprocess_views_like_row', $functions);
	}

	public function testThemeUsesTheFirstSuggestionThatIsRegistered(): void
	{
		$this->container->get('theme_installer')->install(['stark']);
		$this->container
			->get('theme.manager')
			->setActiveTheme(
				$this->container->get('theme.initialization')->getActiveThemeByName('stark'),
			);

		$output = (string) theme(
			['anachron_no_such_suggestion', 'item_list'],
			['items' => ['one']],
		);

		self::assertStringContainsString('one', $output);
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

	public function testAUsernameGivenADrupalSevenRowRendersItsName(): void
	{
		$row = new \stdClass();
		$row->uid = 2;
		$row->name = 'Gamma';

		self::assertStringContainsString('Gamma', theme('username', ['account' => $row]));
	}

	public function testAPreviewSectionPreprocessLeavesADrupalSevenViewToTheModuleHandler(): void
	{
		$variables = ['view' => new \stdClass(), 'section' => 'title'];

		Registry::preprocessViewPreviewSection($variables, 'views_ui_view_preview_section', []);

		self::assertArrayNotHasKey('title', $variables);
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

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration;

use Drupflare\Anachron\Drupal\EventSubscriber\HookStreamWrappers;

final class LegacyHookBridgeTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['legacy_hooks_example'];
	}

	public function testModulesUninstalledRunsDrupalSevenModulesDisabled(): void
	{
		$this->container
			->get('module_handler')
			->invokeAll('modules_uninstalled', [['legacy_hooks_example_gone'], false]);

		self::assertSame(
			['legacy_hooks_example_gone'],
			$this->container->get('state')->get('legacy_hooks_example.modules_disabled'),
		);
	}

	public function testThemesInstalledAndUninstalledRunTheDrupalSevenThemeHooks(): void
	{
		$handler = $this->container->get('module_handler');
		$handler->invokeAll('themes_installed', [['legacy_theme']]);
		self::assertSame(
			['legacy_theme'],
			$this->container->get('state')->get('legacy_hooks_example.themes_enabled'),
		);

		$handler->invokeAll('themes_uninstalled', [['legacy_theme']]);
		self::assertSame(
			['legacy_theme'],
			$this->container->get('state')->get('legacy_hooks_example.themes_disabled'),
		);
	}

	public function testSchemaAlterAddsTheDrupalSevenTable(): void
	{
		self::assertArrayHasKey('legacy_hooks_example_table', drupal_get_schema(rebuild: true));
		self::assertSame(
			['id' => ['type' => 'int', 'not null' => true]],
			drupal_get_schema('legacy_hooks_example_table')['fields'],
		);
	}

	public function testLibraryAlterChangesTheDrupalElevenLibrary(): void
	{
		$libraries = $this->container
			->get('library.discovery')
			->getLibrariesByExtension('legacy_hooks_example');

		self::assertSame('7.x-9.9', $libraries['example']['version']);
		$js = array_column($libraries['example']['js'], 'data');
		self::assertStringEndsWith('legacy_hooks_example/js/example.js', $js[0]);
		self::assertSame('sites/legacy_hooks/example.js', $js[1]);
		self::assertSame(['core/drupal'], $libraries['example']['dependencies']);
		$css = [];
		array_walk_recursive($libraries['example']['css'], static function (
			mixed $value,
			string|int $key,
		) use (&$css): void {
			if ($key === 'data') {
				$css[] = $value;
			}
		});
		self::assertCount(2, $css);
		self::assertStringEndsWith('legacy_hooks_example/base/example.css', $css[0]);
		self::assertStringEndsWith('legacy_hooks_example/css/example.css', $css[1]);
	}

	public function testCronQueueInfoBecomesAWorkerThatRunsTheCallback(): void
	{
		$manager = $this->container->get('plugin.manager.queue_worker');
		$definition = $manager->getDefinitions()['legacy_hooks_example_queue'];
		self::assertSame(30, $definition['cron']['time']);
		self::assertSame('legacy_hooks_example', $definition['provider']);

		$manager->createInstance('legacy_hooks_example_queue')->processItem('queued');
		self::assertSame(
			'queued',
			$this->container->get('state')->get('legacy_hooks_example.worker'),
		);
	}

	public function testStreamWrappersRegisterTheStreamWrapperClassesAndRefuseTheRest(): void
	{
		$this->container->get(HookStreamWrappers::class)->registerWrappers();

		$wrappers = $this->container->get('stream_wrapper_manager')->getWrappers();
		self::assertArrayHasKey('legacy-hooks', $wrappers);
		self::assertArrayNotHasKey('legacy-hooks-bad', $wrappers);
		self::assertContains('legacy-hooks', stream_get_wrappers());
	}
}

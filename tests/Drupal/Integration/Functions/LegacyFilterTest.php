<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class LegacyFilterTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'filter'];

	protected $strictConfigSchema = false;

	protected static function getTestModules(): array
	{
		return ['filter_info_example'];
	}

	public function testEachDrupalSevenFilterGetsAPluginOfItsOwn(): void
	{
		$manager = \Drupal::service('plugin.manager.filter');

		self::assertTrue($manager->hasDefinition('legacy_filter_info_example_upper'));
		$plugin = $manager->createInstance('legacy_filter_info_example_upper');
		self::assertSame('ABC', (string) $plugin->process('abc', 'en'));
	}

	public function testAFormatSavedWithTheFilterLoadsItsPlugin(): void
	{
		$format = (object) [
			'format' => 'legacy_text',
			'name' => 'Legacy text',
			'filters' => [
				'filter_info_example_upper' => [
					'status' => 1,
					'weight' => 0,
					'module' => 'filter_info_example',
				],
			],
		];
		filter_format_save($format);

		$loaded = \Drupal::entityTypeManager()->getStorage('filter_format')->load('legacy_text');
		self::assertNotContains('anachron', $loaded->getDependencies()['module'] ?? []);
		self::assertSame(
			'ABC',
			(string) $loaded->filters('legacy_filter_info_example_upper')->process('abc', 'en'),
		);
	}
}

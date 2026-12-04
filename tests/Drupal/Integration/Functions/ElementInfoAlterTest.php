<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupflare\Anachron\Drupal\Extension\LegacyElementInfoTypes;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class ElementInfoAlterTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'filter'];

	protected static function getTestModules(): array
	{
		return ['element_info_example'];
	}

	public function testAnAlterThatEditsAMissingDrupalSevenTypeNoLongerFatals(): void
	{
		CompatibilityRecord::reset();
		$info = \Drupal::service('plugin.manager.element_info')->getInfo('text_format');

		self::assertContains('element_info_example_pre_render', $info['#pre_render']);
	}

	public function testTheRenderedTypesKeepTheirCallbacksAndTheEditsToThem(): void
	{
		$manager = \Drupal::service('plugin.manager.element_info');

		self::assertContains(
			'element_info_example_pre_render',
			$manager->getInfo('markup')['#pre_render'],
		);
		self::assertContains(
			'element_info_example_last',
			$manager->getInfo('styles')['#pre_render'],
		);
	}

	public function testAnEditToARenderedTypeIsNotRecordedAsDropped(): void
	{
		CompatibilityRecord::reset();
		\Drupal::service('plugin.manager.element_info')->clearCachedDefinitions();
		\Drupal::service('plugin.manager.element_info')->getInfo('text_format');
		$details = array_column(
			array_filter(
				CompatibilityRecord::all(),
				static fn(array $entry) => $entry['shim'] === 'element info alter',
			),
			'detail',
		);

		self::assertSame([], $details);
	}

	public function testATypeDrupalElevenRegistersIsNotStubbed(): void
	{
		$info = ['textfield' => ['#size' => 60]];
		$stubbed = LegacyElementInfoTypes::stub($info);

		self::assertNotContains('textfield', $stubbed);
		self::assertSame(['#size' => 60], $info['textfield']);
		LegacyElementInfoTypes::drop($info, $stubbed);
		self::assertSame(['textfield', 'styles', 'scripts', 'markup'], array_keys($info));
		self::assertSame(['#size' => 60], $info['textfield']);
	}
}

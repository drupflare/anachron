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

	public function testTheStubsDoNotSurviveTheAlter(): void
	{
		$manager = \Drupal::service('plugin.manager.element_info');

		self::assertArrayNotHasKey('#pre_render', $manager->getInfo('styles'));
		self::assertArrayNotHasKey('#pre_render', $manager->getInfo('markup'));
	}

	public function testEachDroppedChangeIsRecordedAsRefused(): void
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

		self::assertContains(
			'changes to the styles element dropped: Drupal 11 has no such element type',
			$details,
		);
	}

	public function testATypeDrupalElevenRegistersIsNotStubbed(): void
	{
		$info = ['textfield' => ['#size' => 60]];
		$stubbed = LegacyElementInfoTypes::stub($info);

		self::assertNotContains('textfield', $stubbed);
		self::assertSame(['#size' => 60], $info['textfield']);
		LegacyElementInfoTypes::drop($info, $stubbed);
		self::assertSame(['textfield' => ['#size' => 60]], $info);
	}
}

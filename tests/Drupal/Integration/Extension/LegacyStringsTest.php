<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Extension;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupflare\Anachron\Drupal\Extension\LegacyStrings;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class LegacyStringsTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['legacy_strings_example'];
	}

	public function testAnInfoHookResultHoldsStringsNotMarkupObjects(): void
	{
		$info = module_invoke_all('demo_info');

		self::assertSame('User', $info['user']['label']);
		self::assertSame('U', $info['user']['label'][0]);
		self::assertSame('The account', $info['user']['nested']['help']);
	}

	public function testAnInfoAlterLeavesStringsInTheData(): void
	{
		$info = module_invoke_all('demo_info');

		drupal_alter('demo_info', $info);

		self::assertSame('Altered label', $info['user']['altered']);
	}

	public function testAViewsDataHookResultHoldsStringsNotMarkupObjects(): void
	{
		$data = module_invoke_all('views_data');

		self::assertSame('Plain views data', $data['label']);
	}

	public function testAHookOutsideTheInfoFamilyKeepsItsMarkup(): void
	{
		$data = module_invoke_all('demo_data');

		self::assertInstanceOf(TranslatableMarkup::class, $data['label']);
	}

	public function testPlainConvertsAtAnyDepthAndLeavesOtherObjectsAlone(): void
	{
		$object = new \stdClass();
		$plain = LegacyStrings::plain([
			'a' => new TranslatableMarkup('One'),
			'b' => ['c' => new TranslatableMarkup('Two'), 'd' => $object, 'e' => 5],
		]);

		self::assertSame('One', $plain['a']);
		self::assertSame('Two', $plain['b']['c']);
		self::assertSame($object, $plain['b']['d']);
		self::assertSame(5, $plain['b']['e']);
	}
}

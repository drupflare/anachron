<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Migrate;

use Drupal\field\Plugin\migrate\process\d7\FieldInstanceSettings as CoreFieldInstanceSettings;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\Row;
use Drupflare\Anachron\Drupal\Migrate\FieldInstanceSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;

final class FieldInstanceSettingsTest extends TestCase
{
	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function entityreferenceWithoutSort(): array
	{
		return [
			'sort key missing' => [
				[
					'target_type' => 'commerce_discount_offer',
					'handler_settings' => ['target_bundles' => ['discount' => 'discount']],
				],
			],
			'sort key null' => [
				[
					'target_type' => 'commerce_discount_offer',
					'handler_settings' => ['sort' => null],
				],
			],
			'handler settings missing' => [['target_type' => 'commerce_discount_offer']],
		];
	}

	/**
	 * @param array<string, mixed> $settings
	 * @return array{array<string, mixed>, array<string, mixed>, array<string, mixed>}
	 */
	private static function value(array $settings): array
	{
		return [
			[],
			['type' => 'entityreference_autocomplete'],
			['data' => serialize(['settings' => $settings])],
		];
	}

	private static function row(string $type): Row
	{
		return new Row(['type' => $type], []);
	}

	private static function executable(): MigrateExecutableInterface
	{
		return self::createStub(MigrateExecutableInterface::class);
	}

	#[IgnoreDeprecations]
	#[DataProvider('entityreferenceWithoutSort')]
	public function testMissingSortKeyGetsTheDefaultSort(array $settings): void
	{
		$plugin = new FieldInstanceSettings([], 'd7_field_instance_settings', []);

		$result = $plugin->transform(
			self::value($settings),
			self::executable(),
			self::row('entityreference'),
			'settings',
		);

		$this->assertSame('default:commerce_discount_offer', $result['handler']);
		$this->assertSame(
			['field' => '_none', 'direction' => 'ASC'],
			$result['handler_settings']['sort'],
		);
	}

	#[IgnoreDeprecations]
	public function testRowWithASortKeyMatchesCore(): void
	{
		$settings = [
			'target_type' => 'node',
			'handler_settings' => [
				'target_bundles' => ['page' => 'page'],
				'sort' => ['type' => 'property', 'property' => 'title', 'direction' => 'DESC'],
			],
		];
		$value = self::value($settings);
		$row = self::row('entityreference');
		$executable = self::executable();

		$core = new CoreFieldInstanceSettings([], 'd7_field_instance_settings', []);
		$plugin = new FieldInstanceSettings([], 'd7_field_instance_settings', []);

		$this->assertSame(
			$core->transform($value, $executable, $row, 'settings'),
			$plugin->transform($value, $executable, $row, 'settings'),
		);
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Field;

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\Field\FormatterPluginManager;
use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class FieldFormatterTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['user', 'system', 'field', 'entity_test'];

	protected $strictConfigSchema = false;

	protected static function getTestModules(): array
	{
		return ['field_example'];
	}

	public function testDefinitions(): void
	{
		$fieldFormatterManager = $this->container->get('plugin.manager.field.formatter');
		assert($fieldFormatterManager instanceof FormatterPluginManager);
		self::assertTrue(
			$fieldFormatterManager->hasDefinition(
				'retrofit_field_formatter:field_example_simple_text',
			),
		);
		self::assertTrue(
			$fieldFormatterManager->hasDefinition(
				'retrofit_field_formatter:field_example_color_background',
			),
		);

		self::assertEquals(
			[
				'retrofit_field_formatter:field_example_simple_text',
				'retrofit_field_formatter:field_example_color_background',
			],
			array_keys($fieldFormatterManager->getOptions('retrofit_field:field_example_rgb')),
		);
	}

	public function testSettingsFormAndSummaryCallTheDrupalSevenHooks(): void
	{
		$formatter = $this->formatter();

		$elements = $formatter->settingsForm([], new FormState());
		self::assertSame('textfield', $elements['label_text']['#type']);
		self::assertSame(['Label: Colour'], $formatter->settingsSummary());
	}

	public function testSettingsChosenInTheUiAreStored(): void
	{
		$formatter = $this->formatter(['label_text' => 'Hue']);

		self::assertSame('Hue', $formatter->getSetting('label_text'));
		self::assertSame(['Label: Hue'], $formatter->settingsSummary());
	}

	public function testDefaultSettingsComeFromTheDrupalSevenFormatterInfo(): void
	{
		self::assertSame('Colour', $this->formatter()->getSetting('label_text'));
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private function formatter(array $settings = []): FormatterBase
	{
		$storage = FieldStorageConfig::create([
			'field_name' => 'field_rgb',
			'type' => 'retrofit_field:field_example_rgb',
			'entity_type' => 'entity_test',
			'cardinality' => 1,
		]);
		$storage->save();
		FieldConfig::create([
			'field_storage' => $storage,
			'bundle' => 'entity_test',
			'required' => true,
		])->save();
		$display = EntityViewDisplay::create([
			'targetEntityType' => 'entity_test',
			'bundle' => 'entity_test',
			'mode' => 'default',
			'status' => true,
		]);
		$display
			->setComponent('field_rgb', [
				'type' => 'retrofit_field_formatter:field_example_simple_text',
				'settings' => $settings,
			])
			->save();
		$formatter = $display->getRenderer('field_rgb');
		self::assertInstanceOf(FormatterBase::class, $formatter);
		return $formatter;
	}
}

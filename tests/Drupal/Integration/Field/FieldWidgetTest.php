<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Field;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Form\FormState;
use Drupal\Core\Field\WidgetPluginManager;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupflare\Anachron\Drupal\Switches;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;
use Symfony\Component\Validator\ConstraintViolationInterface;

final class FieldWidgetTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['user', 'system', 'field', 'entity_test'];

	protected $strictConfigSchema = false;

	protected function setUp(): void
	{
		$GLOBALS['conf'][Switches::LEGACY_FIELD_ACCESS] = true;
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installEntitySchema('entity_test');
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['conf'][Switches::LEGACY_FIELD_ACCESS]);
		parent::tearDown();
	}

	protected static function getTestModules(): array
	{
		return ['field_widget_example'];
	}

	public function testDefinitions(): void
	{
		$widgets = $this->container->get('plugin.manager.field.widget');
		assert($widgets instanceof WidgetPluginManager);
		self::assertTrue(
			$widgets->hasDefinition('retrofit_field_widget:field_widget_example_pair'),
		);
		$definition = $widgets->getDefinition('retrofit_field_widget:field_widget_example_pair');
		self::assertFalse($definition['multiple_values']);
		self::assertEquals(
			['retrofit_field_widget:field_widget_example_pair'],
			array_keys($widgets->getOptions('retrofit_field:field_widget_example_pair')),
		);

		$widget = field_info_widget_types('field_widget_example_pair');
		self::assertEquals('field_widget_example', $widget['module']);
		self::assertEquals(['field_widget_example_pair'], $widget['field types']);
	}

	public function testDefaultSettingsComeFromTheDefinition(): void
	{
		$display = $this->widgetDisplay();
		self::assertEquals(['size' => 20], $display->getRenderer('field_pair')->getSettings());
	}

	public function testFormRendersTwoInputs(): void
	{
		$display = $this->widgetDisplay();
		$form = [];
		$form_state = new FormState();
		$display->buildForm(EntityTest::create(['type' => 'entity_test']), $form, $form_state);

		self::assertSame('textfield', $form['field_pair']['widget'][0]['first']['#type']);
		self::assertSame('textfield', $form['field_pair']['widget'][0]['second']['#type']);
	}

	public function testSubmittedValuesLandInTheColumns(): void
	{
		$display = $this->widgetDisplay();
		$entity = EntityTest::create(['type' => 'entity_test']);
		$form = [];
		$form_state = new FormState();
		$display->buildForm($entity, $form, $form_state);
		$form_state->setValue(['field_pair', 0], ['first' => 'alpha', 'second' => 'beta']);

		$display->extractFormValues($entity, $form, $form_state);

		self::assertSame(
			[['first' => 'alpha', 'second' => 'beta']],
			$entity->get('field_pair')->getValue(),
		);
	}

	public function testErrorMapsThroughTheHook(): void
	{
		$widget = $this->widgetDisplay()->getRenderer('field_pair');
		$violation = $this->createMock(ConstraintViolationInterface::class);
		$violation->method('getCode')->willReturn('field_widget_example_invalid');
		$violation->method('getMessage')->willReturn('Bad pair.');

		$widget->errorElement(['#parents' => ['field_pair', 0]], $violation, [], new FormState());

		self::assertSame(['field_pair][0' => 'Bad pair.'], form_get_errors());
	}

	public function testSettingsFormAndSummary(): void
	{
		$widget = $this->widgetDisplay()->getRenderer('field_pair');

		$form = $widget->settingsForm([], new FormState());

		self::assertSame(20, $form['size']['#default_value']);
		self::assertSame(['size: 20'], $widget->settingsSummary());
	}

	public function testSettingsChosenInTheUiAreStored(): void
	{
		$widget = $this->widgetDisplay(['size' => 7])->getRenderer('field_pair');

		self::assertSame(7, $widget->getSetting('size'));
		self::assertSame(['size: 7'], $widget->settingsSummary());
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private function widgetDisplay(array $settings = []): EntityFormDisplay
	{
		$this->createField('field_pair', 'retrofit_field:field_widget_example_pair', 1);
		$display = EntityFormDisplay::create([
			'targetEntityType' => 'entity_test',
			'bundle' => 'entity_test',
			'mode' => 'default',
			'status' => true,
		]);
		$display
			->setComponent('field_pair', [
				'type' => 'retrofit_field_widget:field_widget_example_pair',
				'settings' => $settings,
			])
			->save();
		return $display;
	}

	private function createField(string $name, string $type, int $cardinality): void
	{
		$storage = FieldStorageConfig::create([
			'field_name' => $name,
			'type' => $type,
			'entity_type' => 'entity_test',
			'cardinality' => $cardinality,
		]);
		$storage->save();
		FieldConfig::create([
			'field_storage' => $storage,
			'bundle' => 'entity_test',
			'required' => true,
		])->save();
	}
}

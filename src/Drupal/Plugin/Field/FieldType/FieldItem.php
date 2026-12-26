<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Plugin\Field\FieldType;

use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;
use Drupal\field\FieldConfigInterface;
use Drupal\field\FieldStorageConfigInterface;
use Drupflare\Anachron\Drupal\Field\LegacyFieldInstance;

/**
 * @FieldType(
 *     id = "retrofit_field",
 *     deriver = "\Drupflare\Anachron\Drupal\Plugin\Derivative\FieldItemDeriver",
 *     list_class = "\Drupflare\Anachron\Drupal\Plugin\Field\FieldType\FieldItemList"
 * )
 */
final class FieldItem extends FieldItemBase
{
	public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition)
	{
		$properties = [];
		foreach (self::schema($field_definition)['columns'] as $column => $settings) {
			$type = match ($settings['type']) {
				'blob' => 'string_long',
				'char' => 'string',
				'datetime' => 'string',
				'timestamp' => 'string',
				'float' => 'float',
				'int' => 'integer',
				'numeric' => 'string',
				'serial' => 'integer',
				'text' => 'string',
				'varchar' => 'string',
				default => throw new \RuntimeException(
					"Could not determine field property definition for column $column of type {$settings['type']}",
				),
			};
			$properties[$column] = DataDefinition::create($type)
				->setLabel(new TranslatableMarkup($column))
				// core creates a required column NOT NULL, so this follows the drupal 7 schema
				->setRequired(!empty($settings['not null']));
		}
		return $properties;
	}

	public static function schema(FieldStorageDefinitionInterface $field_definition): array
	{
		if ($field_definition instanceof FieldStorageConfigInterface) {
			$provider = $field_definition->getTypeProvider();
		} else {
			$provider = $field_definition->getProvider();
		}
		\Drupal::moduleHandler()->loadInclude($provider, 'install');
		$callable = $provider . '_field_schema';
		if (!is_callable($callable)) {
			return [];
		}
		// hook_field_schema() reads the Drupal 7 field array; columns are what it is asked for
		$schema = $callable([
			'field_name' => $field_definition->getName(),
			'type' => preg_replace('/^retrofit_field:/', '', $field_definition->getType()),
			'module' => $provider,
			'settings' => $field_definition->getSettings(),
			'cardinality' => $field_definition->getCardinality(),
		]);
		return $schema;
	}

	public static function mainPropertyName()
	{
		// @todo find a way to return the main property from schema, without invoking the hook directly.
		//   maybe the deriver invokes it and sets schema in the plugin definition.
		return parent::mainPropertyName();
	}

	public function storageSettingsForm(array &$form, FormStateInterface $form_state, $has_data)
	{
		$callable = $this->getPluginDefinition()['provider'] . '_field_settings_form';
		$definition = $this->getFieldDefinition();
		$storage =
			$definition instanceof FieldConfigInterface
				? $definition->getFieldStorageDefinition()
				: $definition;
		if (!is_callable($callable) || !($storage instanceof FieldStorageConfigInterface)) {
			return [];
		}
		$instance =
			$definition instanceof FieldConfigInterface ? new LegacyFieldInstance($definition) : [];
		$additions = $callable(anachron_legacy_field($storage), $instance, $has_data);
		return is_array($additions) ? $additions : [];
	}

	public function isEmpty(): bool
	{
		$callable = $this->getPluginDefinition()['provider'] . '_field_is_empty';
		if (!is_callable($callable)) {
			return parent::isEmpty();
		}
		$definition = $this->getFieldDefinition();
		// hook_field_is_empty() reads the drupal 7 field array
		return $callable(new DecoratedFieldItem($this), [
			'field_name' => $definition->getName(),
			'type' => preg_replace('/^retrofit_field:/', '', (string) $definition->getType()),
			'settings' => $definition->getSettings(),
			'cardinality' => $definition->getFieldStorageDefinition()->getCardinality(),
		]);
	}
}

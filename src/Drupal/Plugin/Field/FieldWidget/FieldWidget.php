<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Plugin\Field\FieldWidget;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetBase;
use Drupal\Core\Form\FormStateInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * @FieldWidget(
 *   id = "retrofit_field_widget",
 *   deriver = "\Drupflare\Anachron\Drupal\Plugin\Derivative\FieldWidgetDeriver",
 * )
 */
final class FieldWidget extends WidgetBase
{
	/**
	 * The Drupal 7 field and instance arrays, set by form() for the element calls that follow.
	 *
	 * @var array{0: array<string, mixed>, 1: array<string, mixed>}|null
	 */
	private ?array $legacy = null;

	public function getSettings()
	{
		return parent::getSettings() + ($this->pluginDefinition['settings'] ?? []);
	}

	public function form(
		FieldItemListInterface $items,
		array &$form,
		FormStateInterface $form_state,
		$get_delta = null,
	) {
		$this->legacy = $this->legacyState();
		if ($this->legacy !== null) {
			$entity_type = $this->fieldDefinition->getTargetEntityTypeId();
			$widget = $this->legacy[1]['widget'];
			$context = [
				'entity_type' => $entity_type,
				'entity' => $items->getEntity(),
				'field' => $this->legacy[0],
				'instance' => $this->legacy[1],
			];
			drupal_alter(
				['field_widget_properties', "field_widget_properties_$entity_type"],
				$widget,
				$context,
			);
			$this->legacy[1]['widget'] = $widget;
		}
		return parent::form($items, $form, $form_state, $get_delta);
	}

	public function formElement(
		FieldItemListInterface $items,
		$delta,
		array $element,
		array &$form,
		FormStateInterface $form_state,
	) {
		$callable = $this->pluginDefinition['provider'] . '_field_widget_form';
		$state = $this->legacy ?? $this->legacyState();
		if (!is_callable($callable) || $state === null) {
			CompatibilityRecord::note(
				"$callable()",
				CompatibilityRecord::REFUSED,
				'no form hook or field instance for this widget, so the element stays as Drupal 11 built it',
			);
			return $element;
		}
		[$field, $instance] = $state;
		$langcode = $items->getLangcode();
		$element += [
			'#entity_type' => $this->fieldDefinition->getTargetEntityTypeId(),
			'#bundle' => $this->fieldDefinition->getTargetBundle(),
			'#field_name' => $this->fieldDefinition->getName(),
			'#language' => $langcode,
			'#field_parents' => $form['#parents'] ?? [],
			'#columns' => array_keys($field['columns']),
			'#delta' => $delta,
			'#weight' => $delta,
		];
		$result = $callable(
			$form,
			$form_state,
			$field,
			$instance,
			$langcode,
			$items->getValue(),
			$delta,
			$element,
		);
		return $result ?: [];
	}

	public function settingsForm(array $form, FormStateInterface $form_state)
	{
		$callable = $this->pluginDefinition['provider'] . '_field_widget_settings_form';
		$state = $this->legacyState();
		if (!is_callable($callable) || $state === null) {
			return parent::settingsForm($form, $form_state);
		}
		return $callable($state[0], $state[1]);
	}

	public function settingsSummary()
	{
		$summary = [];
		foreach ($this->getSettings() as $key => $value) {
			$summary[] = "$key: " . (is_string($value) ? $value : json_encode($value));
		}
		return $summary;
	}

	public function errorElement(
		array $element,
		ConstraintViolationInterface $error,
		array $form,
		FormStateInterface $form_state,
	) {
		$callable = $this->pluginDefinition['provider'] . '_field_widget_error';
		if (!is_callable($callable)) {
			return parent::errorElement($element, $error, $form, $form_state);
		}
		$callable(
			$element,
			['error' => $error->getCode(), 'message' => (string) $error->getMessage()],
			$form,
			$form_state,
		);
		return $element;
	}

	// ponytail: loads every field storage on each call; cache per form build if form builds get slow
	/**
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null
	 */
	private function legacyState(): ?array
	{
		$name = $this->fieldDefinition->getName();
		$instance = field_info_instance(
			$this->fieldDefinition->getTargetEntityTypeId(),
			$name,
			$this->fieldDefinition->getTargetBundle(),
		);
		$field = field_info_field($name);
		if ($instance === null || $field === null) {
			return null;
		}
		$array = $instance->toArray();
		$array['widget'] = [
			'type' => $this->getDerivativeId(),
			'module' => $this->pluginDefinition['provider'],
			'settings' => $this->getSettings(),
			'weight' => $array['widget']['weight'],
		];
		return [$field, $array];
	}
}

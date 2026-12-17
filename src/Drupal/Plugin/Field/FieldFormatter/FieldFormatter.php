<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\field\FieldConfigInterface;
use Drupal\field\FieldStorageConfigInterface;
use Drupflare\Anachron\Drupal\Field\LegacyFieldInstance;

/**
 * @FieldFormatter(
 *   id = "retrofit_field_formatter",
 *   deriver = "\Drupflare\Anachron\Drupal\Plugin\Derivative\FieldFormatterDeriver",
 * )
 */
final class FieldFormatter extends FormatterBase
{
	public function viewElements(FieldItemListInterface $items, $langcode)
	{
		$element = [];
		$callable = $this->pluginDefinition['provider'] . '_field_formatter_view';
		if (is_callable($callable)) {
			$element = $callable(
				$items->getEntity()->getEntityTypeId(),
				$items->getEntity(),
				$items->getFieldDefinition(),
				$items->getFieldDefinition()->getFieldStorageDefinition(),
				$items->getLangcode(),
				$items,
				[
					'type' => $this->getDerivativeId(),
					'settings' => $this->configuration,
				],
			);
		}
		return $element;
	}

	public function settingsForm(array $form, FormStateInterface $form_state)
	{
		$callable = $this->pluginDefinition['provider'] . '_field_formatter_settings_form';
		$legacy = $this->legacyArguments();
		if (!is_callable($callable) || $legacy === null) {
			return [];
		}
		[$field, $instance] = $legacy;
		return $callable($field, $instance, $this->viewMode, $form, $form_state) ?? [];
	}

	public function settingsSummary()
	{
		$callable = $this->pluginDefinition['provider'] . '_field_formatter_settings_summary';
		$legacy = $this->legacyArguments();
		if (!is_callable($callable) || $legacy === null) {
			return [];
		}
		[$field, $instance] = $legacy;
		$summary = $callable($field, $instance, $this->viewMode);
		return $summary ? [(string) $summary] : [];
	}

	public function prepareView(array $entities_items)
	{
		$type = \Drupal::service('plugin.manager.field.field_type')->getDefinition(
			$this->fieldDefinition->getType(),
			false,
		);
		$provider = $type['provider'] ?? null;
		$callable = $provider . '_field_prepare_view';
		$legacy = $this->legacyArguments();
		if (
			$entities_items === [] ||
			$provider === null ||
			!is_callable($callable) ||
			$legacy === null
		) {
			return;
		}
		[$field, $instance] = $legacy;
		$byLangcode = [];
		foreach ($entities_items as $id => $list) {
			$byLangcode[$list->getLangcode()][$id] = $list;
		}
		foreach ($byLangcode as $langcode => $lists) {
			$entities = [];
			$instances = [];
			$items = [];
			foreach ($lists as $id => $list) {
				$entities[$id] = $list->getEntity();
				$instances[$id] = $instance;
				$items[$id] = $list->getValue();
			}
			$before = $items;
			$callable(
				$this->fieldDefinition->getTargetEntityTypeId(),
				$entities,
				$field,
				$instances,
				$langcode,
				$items,
				null,
			);
			foreach ($lists as $id => $list) {
				if (($items[$id] ?? []) !== $before[$id]) {
					$list->setValue($items[$id] ?? []);
				}
			}
		}
	}

	/**
	 * The static defaultSettings() cannot see the Drupal 7 definition of a derived formatter.
	 */
	protected function mergeDefaults()
	{
		$this->settings += $this->pluginDefinition['field_formatter_info']['settings'] ?? [];
		$this->defaultSettingsMerged = true;
	}

	/**
	 * Null for a base field, which has no Drupal 7 instance.
	 *
	 * @return array{0: array<string, mixed>, 1: LegacyFieldInstance}|null
	 */
	private function legacyArguments(): ?array
	{
		$definition = $this->fieldDefinition;
		if (!($definition instanceof FieldConfigInterface)) {
			return null;
		}
		$storage = $definition->getFieldStorageDefinition();
		if (!($storage instanceof FieldStorageConfigInterface)) {
			return null;
		}
		return [anachron_legacy_field($storage), new LegacyFieldInstance($definition)];
	}
}

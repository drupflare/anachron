<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\FormValidator as CoreFormValidator;
use Drupal\Core\Form\OptGroup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupflare\Anachron\Drupal\Render\LegacyElements;

/**
 * The form validator, making arrays of the scalar field values a Drupal 7 handler leaves behind.
 *
 * A Drupal 7 validate handler may set `$form_state['values']['status'] = 0`. The entity form reads
 * the widget values in its own validation, which runs after the handler, and a Drupal 11 widget
 * throws on a scalar. Each handler runs on its own so its values are wrapped before the next one.
 */
class FormValidator extends CoreFormValidator
{
	public function validateForm($form_id, &$form, FormStateInterface &$form_state)
	{
		// drupal 7 cleared its form errors for each form, in drupal_process_form().
		form_clear_error();
		parent::validateForm($form_id, $form, $form_state);
	}

	protected function doValidateForm(&$elements, FormStateInterface &$form_state, $form_id = null)
	{
		if ($form_state->getFormObject() instanceof DrupalGetForm) {
			$this->checkDrupalSevenChoice($elements, $form_state);
		}
		parent::doValidateForm($elements, $form_state, $form_id);
		// element validators run inside core's recursion, so their form_error() is copied here.
		$this->forwardFormSetErrors($form_state);
	}

	private function checkDrupalSevenChoices(array &$element, FormStateInterface $form_state): void
	{
		$this->checkDrupalSevenChoice($element, $form_state);
		foreach ($element as $key => &$child) {
			if (is_array($child) && !str_starts_with((string) $key, '#')) {
				$this->checkDrupalSevenChoices($child, $form_state);
			}
		}
		unset($child);
	}

	// core's own choice check reports a different message than drupal 7's _form_validate().
	private function checkDrupalSevenChoice(array &$element, FormStateInterface $form_state): void
	{
		if (
			empty($element['#needs_validation']) ||
			!empty($element['#validated']) ||
			!isset($element['#options'], $element['#value']) ||
			!in_array($element['#type'] ?? null, ['select', 'radios', 'checkboxes'], true)
		) {
			return;
		}
		if (
			$element['#type'] === 'select' &&
			empty($element['#multiple']) &&
			!empty($element['#required']) &&
			!isset($element['#default_value']) &&
			$element['#value'] === ($element['#empty_value'] ?? '')
		) {
			return;
		}
		$options =
			$element['#type'] === 'select'
				? OptGroup::flattenOptions($element['#options'])
				: $element['#options'];
		$value = $element['#value'];
		if ($element['#type'] === 'checkboxes' && is_array($value)) {
			$values = array_keys($value);
		} else {
			$values = is_array($value) ? $value : [$value];
		}
		$name = $element['#title'] ?? ($element['#parents'][0] ?? '');
		// drupal 7 had no limited validation, so a button's #limit_validation_errors does not hide this.
		$limit = $form_state->getLimitValidationErrors();
		$form_state->setLimitValidationErrors(null);
		try {
			foreach ($values as $value) {
				if (!isset($options[$value])) {
					$message = new TranslatableMarkup(
						'An illegal choice has been detected. Please contact the site administrator.',
					);
					$form_state->setError($element, $message);
					form_set_error(implode('][', $element['#parents']), $message);
					watchdog(
						'form',
						'Illegal choice %choice in %name element.',
						['%choice' => $value, '%name' => $name],
						WATCHDOG_ERROR,
					);
				}
			}
		} finally {
			$form_state->setLimitValidationErrors($limit);
		}
	}

	/**
	 * Runs the validate handlers one at a time.
	 *
	 * @param array<int|string, mixed> $form
	 *   The form.
	 * @param FormStateInterface $form_state
	 *   The form state.
	 */
	public function executeValidateHandlers(&$form, FormStateInterface &$form_state)
	{
		// a button with its own validate handlers skips the element checks, drupal 7 ran them first.
		if (($form_state->getBuildInfo()['callback_object'] ?? null) instanceof DrupalGetForm) {
			$this->checkDrupalSevenChoices($form, $form_state);
		}
		$original = $form_state->getValidateHandlers();
		$handlers = $original ?: $form['#validate'] ?? [];
		foreach ($handlers as $handler) {
			$form_state->setValidateHandlers([$handler]);
			try {
				parent::executeValidateHandlers($form, $form_state);
			} finally {
				$form_state->setValidateHandlers($original);
			}
			if (is_string($handler)) {
				$this->forwardFormSetErrors($form_state);
				LegacyElements::wrapScalarFieldValues($form, $form_state);
			}
		}
	}

	// a button's validate handlers replace the form's own, so copy errors after each handler.
	private function forwardFormSetErrors(FormStateInterface $form_state): void
	{
		foreach (form_get_errors() ?? [] as $name => $message) {
			$form_state->setErrorByName((string) $name, $message);
		}
	}
}

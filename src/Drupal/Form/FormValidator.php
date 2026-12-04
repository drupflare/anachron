<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\FormValidator as CoreFormValidator;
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
				LegacyElements::wrapScalarFieldValues($form, $form_state);
			}
		}
	}
}

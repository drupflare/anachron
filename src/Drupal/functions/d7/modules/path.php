<?php

/**
 * @file
 * Drupal 7 functions from modules/path.
 */

declare(strict_types=1);

use Drupal\Core\Form\FormStateInterface;

if (!function_exists('path_form_element_validate')) {
	/**
	 * Trims a submitted URL alias and rejects one that is already in use, as Drupal 7 did.
	 *
	 * A Drupal 11 form keeps the alias under the path widget, not in `$form_state['values']['path']`,
	 * and the widget validates it. With no alias in the Drupal 7 place there is nothing to check.
	 *
	 * @param array $element
	 *   The path element.
	 * @param mixed $form_state
	 *   The form state.
	 * @param array $complete_form
	 *   The complete form.
	 */
	function path_form_element_validate($element, &$form_state, $complete_form)
	{
		$values =
			$form_state instanceof FormStateInterface
				? $form_state->getValues()
				: $form_state['values'] ?? [];
		$alias = trim((string) ($values['path']['alias'] ?? ''));
		if ($alias === '') {
			return;
		}
		if (isset($element['alias'])) {
			form_set_value($element['alias'], $alias, $form_state);
		}
		if (isset($values['language']) && isset($element['language'])) {
			form_set_value($element['language'], $values['language'], $form_state);
		}
		$path = $values['path'];
		$query = Drupal::entityTypeManager()
			->getStorage('path_alias')
			->getQuery()
			->accessCheck(false)
			->condition('alias', $alias)
			->condition('langcode', $path['language'] ?? 'und');
		if (!empty($path['source'])) {
			$query->condition('path', '/' . ltrim((string) $path['source'], '/'), '<>');
		}
		if ($query->range(0, 1)->execute()) {
			form_error($element, t('The alias is already in use.'));
		}
	}
}

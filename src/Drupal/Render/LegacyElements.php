<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Render;

use Drupal\Core\Form\FormStateInterface;

/**
 * Removes the children Drupal 7 ignored and Drupal 11 refuses.
 *
 * A Drupal 7 module hides a form element with `$form['options']['status'] = FALSE`. Drupal 7's
 * element_children() listed such a key and the form and render code skipped it. Drupal 11's
 * Element::children() throws for any child that is neither an array nor null.
 */
final class LegacyElements
{
	/**
	 * Unsets each direct child that is a scalar, leaving properties and array children alone.
	 *
	 * @param array<int|string, mixed> $element
	 *   The element, changed in place.
	 */
	public static function dropScalarChildren(array &$element): void
	{
		foreach ($element as $key => $value) {
			if (is_scalar($value) && !(is_string($key) && str_starts_with($key, '#'))) {
				unset($element[$key]);
			}
		}
	}

	/**
	 * Wraps a scalar form value that a Drupal 7 handler set for a field with a widget.
	 *
	 * A Drupal 7 node form held `$form_state['values']['status']` as the checkbox value. A Drupal
	 * 11 widget form holds it as `['value' => ...]`, and the widget throws when it gets a scalar. A
	 * handler that sets `$form_state['values']['status'] = 0` is read as setting the widget's
	 * first input.
	 *
	 * @param array<int|string, mixed> $form
	 *   The form.
	 * @param FormStateInterface $state
	 *   The form state, whose values are changed.
	 */
	public static function wrapScalarFieldValues(array $form, FormStateInterface $state): void
	{
		foreach ($state->getValues() as $key => $value) {
			$widget = $form[$key]['widget'] ?? null;
			if (!is_scalar($value) || !is_array($widget)) {
				continue;
			}
			$inputs = array_filter(
				array_keys($widget),
				static fn(int|string $name): bool => is_string($name) &&
					!str_starts_with($name, '#'),
			);
			$first = reset($inputs);
			if ($first !== false && !is_numeric($first)) {
				$state->setValue($key, [$first => $value]);
			}
		}
	}
}

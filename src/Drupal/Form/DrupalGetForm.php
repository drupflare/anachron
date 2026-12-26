<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Form;

use Drupal;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupflare\Anachron\Drupal\Extension\DrupalSevenFailure;
use ParseError;

final class DrupalGetForm extends FormBase
{
	protected string $formId;

	// the builder hook_forms() mapped the form id to
	protected ?string $baseFormId = null;

	public function setFormId(string $formId): void
	{
		$this->formId = $formId;
		$this->baseFormId = null;
	}

	public function getFormId(): string
	{
		return $this->formId;
	}

	public function buildForm(array $form, FormStateInterface $form_state, mixed ...$args): array
	{
		$builder = $this->formId;
		if (!function_exists($builder)) {
			$forms = Drupal::moduleHandler()->invokeAll('forms', [$this->formId, $args]);
			$definition = $forms[$this->formId] ?? [];
			$args = [...$definition['callback arguments'] ?? [], ...$args];
			if (isset($definition['callback'])) {
				$builder = $definition['callback'];
				$this->baseFormId = $definition['base_form_id'] ?? $builder;
				$form_state->addBuildInfo('base_form_id', $this->baseFormId);
			}
			if (isset($definition['wrapper_callback'])) {
				$form = DrupalSevenFailure::run(
					"$this->formId wrapper",
					$definition['wrapper_callback'],
					[$form, $form_state, ...$args],
					$form,
				);
			}
		}
		return DrupalSevenFailure::run(
			"$this->formId build",
			$builder,
			[$form, $form_state, ...$args],
			$form,
		);
	}

	/**
	 * Gives the form's own handler, or the one of the builder it was mapped to, as Drupal 7 did.
	 */
	private function handler(string $suffix): ?string
	{
		foreach ([$this->formId, $this->baseFormId] as $id) {
			if ($id !== null && function_exists($id . $suffix)) {
				return $id . $suffix;
			}
		}
		return null;
	}

	public function validateForm(array &$form, FormStateInterface $form_state)
	{
		// drupal 7 kept no value for a button named '', and its handlers read one as input
		$form_state->unsetValue('');
		$callback = $this->handler('_validate');
		if ($callback === null) {
			return;
		}
		try {
			$callback($form, $form_state);
		} catch (\Throwable $error) {
			DrupalSevenFailure::record($callback, $error);
			$form_state->setErrorByName(
				'',
				$error instanceof ParseError
					? 'Unable to interpret view code.'
					: 'The form could not be validated.',
			);
		}
	}

	public function submitForm(array &$form, FormStateInterface $form_state): void
	{
		$callback = $this->handler('_submit');
		if ($callback === null) {
			return;
		}
		try {
			$callback($form, $form_state);
		} catch (\Throwable $error) {
			DrupalSevenFailure::record($callback, $error);
			Drupal::messenger()->addError('The form could not be submitted.');
		}
	}
}

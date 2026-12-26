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

	public function setFormId(string $formId): void
	{
		$this->formId = $formId;
	}

	public function getFormId(): string
	{
		return $this->formId;
	}

	public function buildForm(array $form, FormStateInterface $form_state, mixed ...$args): array
	{
		return DrupalSevenFailure::run(
			"$this->formId build",
			$this->formId,
			[$form, $form_state, ...$args],
			$form,
		);
	}

	public function validateForm(array &$form, FormStateInterface $form_state)
	{
		// drupal 7 kept no value for a button named '', and its handlers read one as input
		$form_state->unsetValue('');
		$callback = $this->formId . '_validate';
		if (!is_callable($callback)) {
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
		$callback = $this->formId . '_submit';
		if (!is_callable($callback)) {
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

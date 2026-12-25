<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Form;

use Drupal\Core\Form\FormBuilder as CoreFormBuilder;
use Drupal\Core\Form\FormStateInterface;
use Drupflare\Anachron\Drupal\Form\ArrayAccessFormState;
use Drupflare\Anachron\Drupal\Render\LegacyElements;
use function call_user_func;

class FormBuilder extends CoreFormBuilder
{
	/**
	 * Builds an element after dropping the scalar children Drupal 7 skipped.
	 *
	 * @param string $form_id
	 *   The form ID.
	 * @param array<int|string, mixed> $element
	 *   The element.
	 * @param FormStateInterface $form_state
	 *   The form state.
	 * @return array<int|string, mixed>
	 */
	public function doBuildForm($form_id, &$element, FormStateInterface &$form_state)
	{
		if (is_array($element)) {
			LegacyElements::dropScalarChildren($element);
		}
		return parent::doBuildForm($form_id, $element, $form_state);
	}

	/**
	 * A Drupal 7 form is named by its builder function, as drupal_get_form() took it.
	 */
	public function getFormId($form_arg, FormStateInterface &$form_state)
	{
		if (is_string($form_arg) && !class_exists($form_arg) && function_exists($form_arg)) {
			$form_object = \Drupal::classResolver(DrupalGetForm::class);
			$form_object->setFormId($form_arg);
			$form_arg = $form_object;
		}
		return parent::getFormId($form_arg, $form_state);
	}

	/**
	 * @param-out FormStateInterface $form_state
	 */
	public function submitForm($form_arg, FormStateInterface &$form_state, mixed ...$args)
	{
		// the installer's non-interactive submit passes a plain FormState.
		if (!($form_state instanceof ArrayAccessFormState)) {
			$form_state = $this->toArrayAccessState($form_state);
		}
		parent::submitForm($form_arg, $form_state, ...$args);
	}

	/**
	 * @param FormStateInterface|mixed[] $form_state
	 * @param-out FormStateInterface $form_state
	 * @return mixed[]
	 */
	public function buildForm(mixed $form_arg, FormStateInterface|array &$form_state): array
	{
		if ($form_state instanceof FormStateInterface) {
			$form_state = $this->toArrayAccessState($form_state);
		} else {
			$original_form_state = $form_state;
			$form_state = new ArrayAccessFormState();
			foreach ($original_form_state as $offset => $value) {
				$form_state[$offset] = $value;
			}
		}
		return parent::buildForm($form_arg, $form_state);
	}

	private function toArrayAccessState(FormStateInterface $form_state): ArrayAccessFormState
	{
		$original_form_state = $form_state->getCacheableArray() +
			get_object_vars($form_state) + [
				'always_process' => $form_state->getAlwaysProcess(),
				'buttons' => $form_state->getButtons(),
				'cleanValueKeys' => $form_state->getCleanValueKeys(),
				'complete_form' => $form_state->getCompleteForm(),
				'errors' => $form_state->getErrors(),
				'executed' => $form_state->isExecuted(),
				'groups' => $form_state->getGroups(),
				'input' => $form_state->getUserInput(),
				'invalidToken' => $form_state->hasInvalidToken(),
				'limit_validation_errors' => $form_state->getLimitValidationErrors(),
				'method' => match (true) {
					$form_state->isMethodType('POST') => 'POST',
					$form_state->isMethodType('GET') => 'GET',
					$form_state->isMethodType('HEAD') => 'HEAD',
					$form_state->isMethodType('OPTIONS') => 'OPTIONS',
					$form_state->isMethodType('PUT') => 'PUT',
					$form_state->isMethodType('DELETE') => 'DELETE',
					$form_state->isMethodType('TRACE') => 'TRACE',
					$form_state->isMethodType('CONNECT') => 'CONNECT',
					$form_state->isMethodType('PATCH') => 'PATCH',
					default => 'POST',
				},
				'must_validate' => $form_state->isValidationEnforced(),
				'no_redirect' => $form_state->isRedirectDisabled(),
				'rebuild' => $form_state->isRebuilding(),
				'rebuild_info' => $form_state->getRebuildInfo(),
				'redirect' => $form_state->getRedirect(),
				'submitted' => $form_state->isSubmitted(),
				'submit_handlers' => $form_state->getSubmitHandlers(),
				'temporary' => $form_state->getTemporary(),
				'triggering_element' => $form_state->getTriggeringElement(),
				'validate_handlers' => $form_state->getValidateHandlers(),
				'validation_complete' => $form_state->isValidationComplete(),
				'values' => $form_state->getValues(),
				'view' => $form_state->get('view'),
				'display' => $form_state->get('display'),
			];
		$array_form_state = new ArrayAccessFormState(
			call_user_func([get_class($form_state), 'hasAnyErrors']),
		);
		foreach ($original_form_state as $offset => $value) {
			$array_form_state[$offset] = $value;
		}
		return $array_form_state;
	}
}

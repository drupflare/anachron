<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Form;

use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormState;
use Drupflare\Anachron\Drupal\Form\DrupalGetForm;
use Drupflare\Anachron\Drupal\Form\FormValidator;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

require_once __DIR__ . '/../../Unit/Form/fixtures/handlers.php';

final class FormValidatorTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user'];

	public function testTheValidatorIsTheLegacyOne(): void
	{
		self::assertInstanceOf(FormValidator::class, \Drupal::service('form_validator'));
	}

	public function testAScalarFieldValueSetByAProceduralHandlerIsAnArrayWhenTheNextHandlerRuns(): void
	{
		$form = [
			'#validate' => ['anachron_state_test_handler', 'anachron_state_test_reader'],
			'status' => ['widget' => ['value' => ['#type' => 'checkbox']]],
		];
		$state = new FormState();

		\Drupal::service('form_validator')->executeValidateHandlers($form, $state);

		self::assertSame(['value' => 0], $state->getValue('status'));
		self::assertSame(['value' => 0], $state->getValue('seen_by_second'));
	}

	public function testAFormSetErrorFromAButtonValidateHandlerReachesTheFormState(): void
	{
		$form = ['status' => ['widget' => ['value' => ['#type' => 'checkbox']]]];
		$state = new FormState();
		$state->setValidateHandlers(['anachron_state_test_form_error']);

		\Drupal::service('form_validator')->executeValidateHandlers($form, $state);

		self::assertSame(['status' => 'Invalid date format.'], $state->getErrors());
	}

	public function testAFormSetErrorFromAnElementValidatorReachesTheFormState(): void
	{
		$form = [
			'#parents' => [],
			'cache' => [
				'#type' => 'textfield',
				'#title' => 'Lifespan',
				'#value' => 'abc',
				'#parents' => ['cache'],
				'#array_parents' => ['cache'],
				'#needs_validation' => true,
				'#required' => false,
				'#element_validate' => ['anachron_state_test_element_error'],
			],
		];
		$state = $this->choiceState(\Drupal::classResolver(DrupalGetForm::class));

		\Drupal::service('form_validator')->validateForm('anachron_state_test_form', $form, $state);

		self::assertSame(
			['cache' => 'Lifespan must be a positive integer.'],
			array_map('strval', $state->getErrors()),
		);
	}

	public function testAnIllegalSelectChoiceInADrupalSevenFormIsAnError(): void
	{
		$state = $this->choiceState(\Drupal::classResolver(DrupalGetForm::class));
		$form = $this->choiceForm(['zzz']);

		\Drupal::service('form_validator')->validateForm('anachron_choice_test', $form, $state);

		self::assertSame(
			'An illegal choice has been detected. Please contact the site administrator.',
			(string) $state->getErrors()['type'],
		);
	}

	public function testAnIllegalCheckboxChoiceInADrupalSevenFormIsAnErrorWhenAButtonHasItsOwnValidate(): void
	{
		$state = $this->choiceState(\Drupal::classResolver(DrupalGetForm::class));
		$state->setValidateHandlers(['anachron_state_test_handler']);
		$form = [
			'options' => [
				'value' => [
					'#type' => 'checkboxes',
					'#title' => 'Value',
					'#options' => ['all' => 'All', 'page' => 'Page'],
					'#value' => ['zzz' => 'zzz'],
					'#parents' => ['options', 'value'],
					'#needs_validation' => true,
				],
			],
		];

		\Drupal::service('form_validator')->executeValidateHandlers($form, $state);

		self::assertSame(
			[
				'options][value' =>
					'An illegal choice has been detected. Please contact the site administrator.',
			],
			array_map('strval', $state->getErrors()),
		);
	}

	public function testAnIllegalCheckboxChoiceIsRecordedEvenWhenTheButtonLimitsItsErrors(): void
	{
		$state = $this->choiceState(\Drupal::classResolver(DrupalGetForm::class));
		$state->setLimitValidationErrors([]);
		$form = [
			'#parents' => [],
			'options' => [
				'#parents' => ['options'],
				'value' => [
					'#type' => 'checkboxes',
					'#title' => 'Value',
					'#options' => ['all' => 'All', 'page' => 'Page'],
					'#value' => ['zzz' => 'zzz'],
					'#parents' => ['options', 'value'],
					'#needs_validation' => true,
					'#required' => false,
					'#array_parents' => ['options', 'value'],
				],
			],
		];

		\Drupal::service('form_validator')->validateForm('anachron_choice_test', $form, $state);

		$message = 'An illegal choice has been detected. Please contact the site administrator.';
		self::assertSame(['options][value' => $message], array_map('strval', $state->getErrors()));
		self::assertSame(['options][value' => $message], array_map('strval', form_get_errors()));
	}

	public function testAValidSelectChoiceInADrupalSevenFormIsNotAnError(): void
	{
		$state = $this->choiceState(\Drupal::classResolver(DrupalGetForm::class));
		$form = $this->choiceForm(['page']);

		\Drupal::service('form_validator')->validateForm('anachron_choice_test', $form, $state);

		self::assertSame([], $state->getErrors());
	}

	public function testAnIllegalSelectChoiceInAFormThatIsNotDrupalSevenKeepsCoresMessage(): void
	{
		$state = $this->choiceState(\Drupal::classResolver(\Drupal\user\Form\UserLoginForm::class));
		$form = $this->choiceForm(['zzz']);

		\Drupal::service('form_validator')->validateForm('anachron_choice_test', $form, $state);

		self::assertSame(
			'The submitted value zzz in the Type element is not allowed.',
			strip_tags((string) $state->getErrors()['type']),
		);
	}

	public function testAFormSetErrorFromAnEarlierFormDoesNotReachTheNextOne(): void
	{
		form_clear_error();
		form_set_error('stale', 'Left over from another form.');
		$form = ['#validate' => ['anachron_state_test_handler']];
		$state = $this->choiceState(\Drupal::classResolver(DrupalGetForm::class));

		\Drupal::service('form_validator')->validateForm('anachron_state_test_form', $form, $state);

		self::assertArrayNotHasKey('stale', $state->getErrors());
	}

	private function choiceState(FormInterface $form_object): FormState
	{
		$state = new FormState();
		$state->setFormObject($form_object);

		return $state;
	}

	/**
	 * @param mixed[] $value
	 * @return mixed[]
	 */
	private function choiceForm(array $value): array
	{
		return [
			'#parents' => [],
			'type' => [
				'#type' => 'select',
				'#title' => 'Type',
				'#options' => ['page' => 'Page'],
				'#value' => $value,
				'#multiple' => true,
				'#required' => false,
				'#needs_validation' => true,
				'#parents' => ['type'],
				'#array_parents' => ['type'],
			],
		];
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Form;

use Drupal\Core\Form\FormState;
use Drupflare\Anachron\Drupal\Form\DrupalGetForm;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class FormBuilderTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user'];

	protected static function getTestModules(): array
	{
		return ['form_state_example'];
	}

	public function testAFormAlterReadsTheFormStateAsAnArrayWhenTheFormIsBuilt(): void
	{
		$form = \Drupal::formBuilder()->getForm($this->formObject());

		self::assertSame('Form state example', $form['#title']);
	}

	public function testAFormNamedByItsDrupalSevenFunctionIsBuiltByName(): void
	{
		$form = \Drupal::formBuilder()->getForm('form_state_example_form');

		self::assertSame('Form state example', $form['#title']);
	}

	public function testAFormAlterReadsTheFormStateAsAnArrayWhenTheFormIsSubmittedProgrammatically(): void
	{
		$state = new FormState();

		\Drupal::formBuilder()->submitForm($this->formObject(), $state);

		self::assertSame('form_state_example_form', $state['form_state_example']);
	}

	private function formObject(): DrupalGetForm
	{
		$form_object = \Drupal::classResolver(DrupalGetForm::class);
		$form_object->setFormId('form_state_example_form');

		return $form_object;
	}
}

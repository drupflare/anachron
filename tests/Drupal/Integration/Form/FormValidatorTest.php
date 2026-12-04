<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Form;

use Drupal\Core\Form\FormState;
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
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Form;

use Drupal\Core\DependencyInjection\Container;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\FormState;
use Drupflare\Anachron\Drupal\Form\DrupalGetForm;
use PHPUnit\Framework\TestCase;

final class DrupalGetFormTest extends TestCase
{
	protected function tearDown(): void
	{
		\Drupal::unsetContainer();
	}

	public function testAFormMappedByHookFormsUsesTheMappedBuilderAndItsHandlers(): void
	{
		$file = tempnam(sys_get_temp_dir(), 'anachron-form-');
		file_put_contents(
			$file,
			'<?php function anachron_mapped_probe_form($form, &$form_state, $extra, $product)' .
				' { return ["#args" => [$extra, $product]]; }' .
				' function anachron_mapped_probe_form_submit(&$form, $form_state)' .
				' { $GLOBALS["anachron_mapped_submitted"] = true; }',
		);
		require_once $file;
		unlink($file);
		$modules = $this->createStub(ModuleHandlerInterface::class);
		$modules->method('invokeAll')->willReturn([
			'anachron_wrapper_probe' => [
				'callback' => 'anachron_mapped_probe_form',
				'callback arguments' => ['extra'],
			],
		]);
		$container = new Container();
		$container->set('module_handler', $modules);
		\Drupal::setContainer($container);
		$state = new FormState();
		$target = new DrupalGetForm();
		$target->setFormId('anachron_wrapper_probe');

		$form = $target->buildForm([], $state, 'product');
		$target->submitForm($form, $state);

		self::assertSame(['extra', 'product'], $form['#args']);
		self::assertSame('anachron_mapped_probe_form', $state->getBuildInfo()['base_form_id']);
		self::assertTrue($GLOBALS['anachron_mapped_submitted']);
		unset($GLOBALS['anachron_mapped_submitted']);
	}

	public function testAButtonWithAnEmptyNameLeavesNoValueForTheDrupalSevenHandlers(): void
	{
		// the handler is a global function, so it is declared from a file outside this namespace
		$file = tempnam(sys_get_temp_dir(), 'anachron-form-');
		file_put_contents(
			$file,
			'<?php function anachron_empty_name_probe_validate(&$form, $form_state) {' .
				' $GLOBALS["anachron_empty_name_values"] = $form_state->getValues(); }',
		);
		require_once $file;
		unlink($file);
		$form = [];
		$state = (new FormState())->setValues(['' => 'Apply', 'title' => 'x']);
		$target = new DrupalGetForm();
		$target->setFormId('anachron_empty_name_probe');

		$target->validateForm($form, $state);

		self::assertSame(['title' => 'x'], $GLOBALS['anachron_empty_name_values']);
		unset($GLOBALS['anachron_empty_name_values']);
	}
}

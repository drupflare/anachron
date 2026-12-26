<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Form;

use Drupal\Core\Form\FormState;
use Drupflare\Anachron\Drupal\Form\DrupalGetForm;
use PHPUnit\Framework\TestCase;

final class DrupalGetFormTest extends TestCase
{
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

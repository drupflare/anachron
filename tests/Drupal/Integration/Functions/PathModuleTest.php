<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupal\Core\Form\FormState;
use Drupal\path_alias\Entity\PathAlias;
use Drupflare\Anachron\Drupal\Form\ArrayAccessFormState;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class PathModuleTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'path_alias'];

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('path_alias');
		PathAlias::create(['path' => '/node/1', 'alias' => '/taken', 'langcode' => 'und'])->save();
		drupal_static_reset('form_set_error');
	}

	private function element(): array
	{
		return ['#parents' => ['path'], 'alias' => ['#parents' => ['path', 'alias']]];
	}

	public function testADuplicateAliasInTheDrupalSevenFormValuesIsAnError(): void
	{
		$state = new ArrayAccessFormState();
		$state->setValue('path', ['alias' => '/taken', 'language' => 'und', 'source' => 'node/2']);
		$element = $this->element();

		path_form_element_validate($element, $state, []);

		self::assertNotEmpty(form_get_errors());
	}

	public function testAFreeAliasIsAcceptedAndTrimmed(): void
	{
		$state = new ArrayAccessFormState();
		$state->setValue('path', ['alias' => '  /free ', 'language' => 'und']);
		$element = $this->element();

		path_form_element_validate($element, $state, []);

		self::assertEmpty(form_get_errors());
		self::assertSame('/free', $state->getValue(['path', 'alias']));
	}

	public function testAFormWithTheAliasUnderTheWidgetIsLeftToTheWidget(): void
	{
		$state = new FormState();
		$state->setValue('path', ['widget' => [['alias' => '/taken']]]);
		$element = $this->element();

		path_form_element_validate($element, $state, []);

		self::assertEmpty(form_get_errors());
	}
}

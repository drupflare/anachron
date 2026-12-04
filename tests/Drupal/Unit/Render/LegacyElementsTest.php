<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Render;

use Drupal\Core\Form\FormState;
use Drupflare\Anachron\Drupal\Render\LegacyElements;
use PHPUnit\Framework\TestCase;

final class LegacyElementsTest extends TestCase
{
	public function testScalarChildrenAreDroppedAndTheRestIsKept(): void
	{
		$element = [
			'#type' => 'fieldset',
			'#access' => false,
			'status' => false,
			'note' => 'text',
			'empty' => null,
			'child' => ['#markup' => 'x', 'inner' => false],
		];

		LegacyElements::dropScalarChildren($element);

		self::assertSame(
			[
				'#type' => 'fieldset',
				'#access' => false,
				'empty' => null,
				'child' => ['#markup' => 'x', 'inner' => false],
			],
			$element,
		);
	}

	public function testAScalarValueForAFieldWithAWidgetIsWrappedInItsFirstInput(): void
	{
		$form = [
			'status' => ['widget' => ['value' => ['#type' => 'checkbox'], '#cardinality' => 1]],
			'title' => ['widget' => [['value' => ['#type' => 'textfield']]]],
			'plain' => ['#type' => 'textfield'],
		];
		$state = new FormState();
		$state->setValue('status', 0);
		$state->setValue('title', ['value' => 'kept']);
		$state->setValue('plain', 5);

		LegacyElements::wrapScalarFieldValues($form, $state);

		self::assertSame(['value' => 0], $state->getValue('status'));
		self::assertSame(['value' => 'kept'], $state->getValue('title'));
		self::assertSame(5, $state->getValue('plain'));
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupal\Core\Form\FormState;
use Drupflare\Anachron\Drupal\Extension\DrupalSevenFailure;
use Drupflare\Anachron\Drupal\Form\DrupalGetForm;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\TestCase;

final class DrupalSevenFailureTest extends TestCase
{
	protected function setUp(): void
	{
		CompatibilityRecord::reset();
	}

	public function testAThrowingImplementationReturnsTheFallbackAndIsRecorded(): void
	{
		$result = DrupalSevenFailure::run(
			'node_view',
			static function (): never {
				throw new \RuntimeException('view broke');
			},
			[],
			'fallback',
		);

		$this->assertSame('fallback', $result);
		$entries = CompatibilityRecord::all();
		$this->assertCount(1, $entries);
		$this->assertSame(CompatibilityRecord::REFUSED, $entries[0]['outcome']);
		$this->assertStringContainsString(
			'node_view raised RuntimeException at ',
			$entries[0]['detail'],
		);
		$this->assertStringContainsString(__FILE__ . ':', $entries[0]['detail']);
		$this->assertStringContainsString('view broke', $entries[0]['detail']);
	}

	public function testAnImplementationThatReturnsKeepsItsResultAndRecordsNothing(): void
	{
		$this->assertSame(
			3,
			DrupalSevenFailure::run(
				'node_view',
				static fn(int $a, int $b): int => $a + $b,
				[1, 2],
				null,
			),
		);
		$this->assertSame([], CompatibilityRecord::all());
	}

	public function testTheArgumentsStayReferencesSoAnImplementationCanEditThem(): void
	{
		$build = ['a' => 1];
		DrupalSevenFailure::run(
			'user_view',
			static function (array &$target): void {
				$target['b'] = 2;
			},
			[&$build],
			null,
		);
		$this->assertSame(['a' => 1, 'b' => 2], $build);
	}

	public function testAParseErrorInAValidateHandlerSetsTheViewCodeFormError(): void
	{
		$handler = new DrupalGetForm();
		$handler->setFormId(__NAMESPACE__ . '\anachron_failure_test_form');
		$state = new FormState();
		$form = [];
		$handler->validateForm($form, $state);

		$this->assertSame(['' => 'Unable to interpret view code.'], $state->getErrors());
		$this->assertCount(1, CompatibilityRecord::all());
	}
}

function anachron_failure_test_form_validate(array &$form, FormState $state): void
{
	throw new \ParseError('syntax error');
}

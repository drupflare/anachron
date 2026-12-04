<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Form;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\Url;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupflare\Anachron\Drupal\Form\ArrayAccessFormState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class ArrayAccessFormStateTest extends TestCase
{
	protected function tearDown(): void
	{
		(new ReflectionProperty(FormState::class, 'anyErrors'))->setValue(null, false);
	}

	/**
	 * @return array<string, array{string, mixed, callable}>
	 */
	public static function valueKeys(): array
	{
		return [
			'input' => ['input', ['title' => 'x'], fn($s) => $s->getUserInput()],
			'values' => ['values', ['title' => 'x'], fn($s) => $s->getValues()],
			'storage' => ['storage', ['a' => 1], fn($s) => $s->getStorage()],
			'build_info' => ['build_info', ['form_id' => 'f'], fn($s) => $s->getBuildInfo()],
			'complete form' => [
				'complete form',
				['#type' => 'form'],
				fn($s) => $s->getCompleteForm(),
			],
			'complete_form' => [
				'complete_form',
				['#type' => 'form'],
				fn($s) => $s->getCompleteForm(),
			],
			'triggering_element' => [
				'triggering_element',
				['#name' => 'op'],
				fn($s) => $s->getTriggeringElement(),
			],
			'clicked_button' => [
				'clicked_button',
				['#name' => 'op'],
				fn($s) => $s->getTriggeringElement(),
			],
			'errors' => ['errors', ['name' => 'Required'], fn($s) => $s->getErrors()],
			'groups' => ['groups', ['g' => 1], fn($s) => $s->getGroups()],
			'buttons' => ['buttons', [['#name' => 'op']], fn($s) => $s->getButtons()],
			'rebuild_info' => ['rebuild_info', ['copy' => true], fn($s) => $s->getRebuildInfo()],
			'validate_handlers' => [
				'validate_handlers',
				['validate_x'],
				fn($s) => $s->getValidateHandlers(),
			],
			'submit_handlers' => [
				'submit_handlers',
				['submit_x'],
				fn($s) => $s->getSubmitHandlers(),
			],
			'temporary' => ['temporary', ['t' => 1], fn($s) => $s->getTemporary()],
			'limit_validation_errors' => [
				'limit_validation_errors',
				[['op']],
				fn($s) => $s->getLimitValidationErrors(),
			],
		];
	}

	/**
	 * @return array<string, array{string, callable}>
	 */
	public static function flagKeys(): array
	{
		return [
			'submitted' => ['submitted', fn($s) => $s->isSubmitted()],
			'executed' => ['executed', fn($s) => $s->isExecuted()],
			'programmed' => ['programmed', fn($s) => $s->isProgrammed()],
			'process_input' => ['process_input', fn($s) => $s->isProcessingInput()],
			'rebuild' => ['rebuild', fn($s) => $s->isRebuilding()],
			'no_redirect' => ['no_redirect', fn($s) => $s->isRedirectDisabled()],
			'always_process' => ['always_process', fn($s) => $s->getAlwaysProcess()],
			'must_validate' => ['must_validate', fn($s) => $s->isValidationEnforced()],
			'has_file_element' => ['has_file_element', fn($s) => $s->hasFileElement()],
			'invalid_token' => ['invalid_token', fn($s) => $s->hasInvalidToken()],
			'validation_complete' => ['validation_complete', fn($s) => $s->isValidationComplete()],
			'programmed_bypass_access_check' => [
				'programmed_bypass_access_check',
				fn($s) => $s->isBypassingProgrammedAccessChecks(),
			],
			'cache' => ['cache', fn($s) => $s->isCached()],
		];
	}

	#[DataProvider('valueKeys')]
	public function testValueKeyReadsAndWritesItsMember(
		string $key,
		mixed $value,
		callable $getter,
	): void {
		$state = new ArrayAccessFormState();
		$state[$key] = $value;

		$this->assertSame($value, $state[$key]);
		$this->assertSame($value, $getter($state));
		$this->assertArrayNotHasKey($key, $state->getStorage());
	}

	#[DataProvider('flagKeys')]
	public function testFlagKeyReadsAndWritesItsMemberBothWays(string $key, callable $getter): void
	{
		$state = new ArrayAccessFormState();
		foreach ([true, false] as $flag) {
			$state[$key] = $flag;
			$this->assertSame($flag, $state[$key], $key);
			$this->assertSame($flag, $getter($state), $key);
		}
		$this->assertArrayNotHasKey($key, $state->getStorage());
	}

	public function testTheEntityOfAnEntityFormIsReadByItsDrupalSevenKey(): void
	{
		$node = $this->createStub(ContentEntityInterface::class);
		$node->method('getEntityTypeId')->willReturn('node');
		$form = $this->createStub(EntityFormInterface::class);
		$form->method('getEntity')->willReturn($node);
		$state = new ArrayAccessFormState();
		$state->addBuildInfo('callback_object', $form);

		$this->assertTrue(isset($state['node']));
		$this->assertInstanceOf(LegacyEntity::class, $state['node']);
		$this->assertSame($state['node'], $state['node']);
		$this->assertSame($node, $state['node']->getEntity());
		$this->assertFalse(isset($state['term']));
	}

	public function testAStoredValueWinsOverTheEntityOfTheForm(): void
	{
		$node = $this->createStub(ContentEntityInterface::class);
		$node->method('getEntityTypeId')->willReturn('node');
		$form = $this->createStub(EntityFormInterface::class);
		$form->method('getEntity')->willReturn($node);
		$state = new ArrayAccessFormState();
		$state->addBuildInfo('callback_object', $form);
		$state['node'] = 'kept';

		$this->assertSame('kept', $state['node']);
	}

	public function testMethodIsStoredUppercased(): void
	{
		$state = new ArrayAccessFormState();
		$state['method'] = 'get';

		$this->assertSame('GET', $state['method']);
		$this->assertTrue($state->isMethodType('GET'));
	}

	public function testCacheIsSetOnAGetRequestWithoutFailing(): void
	{
		$state = new ArrayAccessFormState();
		$state['cache'] = true;

		$this->assertTrue($state->isCached());
	}

	public function testNoCacheTurnsCachingOff(): void
	{
		$state = new ArrayAccessFormState();
		$state['cache'] = true;
		$state['no_cache'] = true;

		$this->assertFalse($state->isCached());
		$this->assertTrue($state['no_cache']);

		$state['no_cache'] = false;
		$this->assertTrue($state->isCached());
	}

	public function testNestedValueWriteReachesTheValuesMember(): void
	{
		$state = new ArrayAccessFormState();
		$state['values']['op'] = 'Save';

		$this->assertSame('Save', $state['values']['op']);
		$this->assertSame(['op' => 'Save'], $state->getValues());
	}

	public function testRedirectStringResolvesToAUrl(): void
	{
		$url = new Url('<front>');
		$validator = $this->createMock(PathValidatorInterface::class);
		$validator->method('getUrlIfValidWithoutAccessCheck')->with('node/1')->willReturn($url);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturn(true);
		$container->method('get')->with('path.validator')->willReturn($validator);
		\Drupal::setContainer($container);

		$state = new ArrayAccessFormState();
		$state['redirect'] = 'node/1';

		$this->assertSame($url, $state['redirect']);
		$this->assertSame($url, $state->getRedirect());
	}

	public function testRedirectAcceptsAUrlObject(): void
	{
		$url = new Url('<front>');
		$state = new ArrayAccessFormState();
		$state['redirect'] = $url;

		$this->assertSame($url, $state->getRedirect());
	}

	public function testEmptyAndIssetReadMemberFlags(): void
	{
		$state = new ArrayAccessFormState();
		$this->assertTrue(empty($state['submitted']));
		$this->assertTrue(isset($state['submitted']));

		$state['submitted'] = true;
		$this->assertFalse(empty($state['submitted']));
		$this->assertTrue(isset($state['submitted']));
	}

	public function testUnknownKeyStaysInStorage(): void
	{
		$state = new ArrayAccessFormState();
		$state['data_for_submission'] = ['a' => 1];

		$this->assertSame(['a' => 1], $state['data_for_submission']);
		$this->assertSame(['data_for_submission' => ['a' => 1]], $state->getStorage());
	}
}

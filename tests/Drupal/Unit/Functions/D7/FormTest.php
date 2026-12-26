<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\State\StateInterface;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;

final class FormTest extends TestCase
{
	/**
	 * @var array<string, mixed>
	 */
	private array $server = [];

	private ?Request $request = null;

	protected function setUp(): void
	{
		$this->server = $_SERVER;
		$this->container([]);
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		unset($GLOBALS['theme'], $GLOBALS['theme_key']);
	}

	protected function tearDown(): void
	{
		$_SERVER = $this->server;
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		drupal_page_is_cacheable(true);
		unset(
			$GLOBALS['timers'],
			$_GET['order'],
			$_GET['sort'],
			$_GET['q'],
			$_GET['page'],
			$_POST['form_build_id'],
		);
		Drupal::unsetContainer();
		parent::tearDown();
	}

	public function testElementValidateNumberSetsAnErrorOnlyForANonNumber(): void
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translateString')
			->willReturnCallback(
				static fn($markup): string => strtr(
					$markup->getUntranslatedString(),
					$markup->getArguments(),
				),
			);
		$this->container([
			'string_translation' => $translation,
			'cache.memory' => $this->memoryCache(),
		]);
		$form_state = [];
		$bad = ['#parents' => ['size'], '#title' => 'Size', '#value' => 'ten'];
		element_validate_number($bad, $form_state);
		$this->assertSame('Size must be a number.', form_get_error($bad));
		$good = ['#parents' => ['count'], '#title' => 'Count', '#value' => '10'];
		element_validate_number($good, $form_state);
		$this->assertNull(form_get_error($good));
	}

	public function testFormGetErrorReturnsTheErrorOfTheNearestParent(): void
	{
		$this->container(['cache.memory' => $this->memoryCache()]);
		$element = ['#parents' => ['address', 'zip']];
		form_error($element, 'Zip is required.');
		$this->assertSame(
			'Zip is required.',
			form_get_error(['#parents' => ['address', 'zip', 'extra']]),
		);
	}

	private function memoryCache(): object
	{
		return new class {
			public function get($cid)
			{
				return false;
			}

			public function set($cid, $data): void {}
		};
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
		$this->request ??= Request::create('/');
		$requestStack = new RequestStack();
		$requestStack->push($this->request);
		$services += [
			'request_stack' => $requestStack,
			'state' => new class {
				public function get($name, $default = null)
				{
					return $default;
				}
			},
			'config.factory' => new class {
				public function get($name)
				{
					return new class {
						public function get($key)
						{
							return null;
						}
					};
				}
			},
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id] ?? null);
		Drupal::setContainer($container);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServicesKeyed(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	/**
	 * Registers form builder, validator and submitter services that log their calls to $log.
	 */
	private function formProcessingContainer(object $log, bool $validation_error = false): void
	{
		$builder = new class ($log) {
			public function __construct(private object $log) {}

			public function buildForm($form_object, &$form_state)
			{
				$this->log->calls[] = 'build';
				$form_state->setSubmitted();
				if ($this->log->cache) {
					$form_state->setFormState(['cache' => true]);
				}
				return ['#built' => true, '#build_id' => 'build-1'];
			}
		};
		$cache = new class ($log) {
			public function __construct(private object $log) {}

			public function deleteCache($form_build_id)
			{
				$this->log->calls[] = 'delete:' . $form_build_id;
			}
		};
		$validator = new class ($log, $validation_error) {
			public function __construct(private object $log, private bool $error) {}

			public function validateForm($form_id, &$form, &$form_state)
			{
				$this->log->calls[] = 'validate';
				if ($this->error) {
					$form_state->setErrorByName('title', 'Required');
				}
			}
		};
		$submitter = new class ($log) {
			public function __construct(private object $log) {}

			public function doSubmitForm(&$form, &$form_state)
			{
				$this->log->calls[] = 'submit';
			}
		};
		$resolver = new class {
			public function getInstanceFromDefinition($class)
			{
				return new class {
					public function setFormId($id) {}
				};
			}
		};
		$this->container([
			'form_builder' => $builder,
			'form_validator' => $validator,
			'form_submitter' => $submitter,
			'form_cache' => $cache,
			'class_resolver' => $resolver,
		]);
	}

	private function formLog(): object
	{
		return new class {
			public array $calls = [];

			public bool $cache = false;
		};
	}

	public function testFormStateDefaultsMatchTheDrupal7Array(): void
	{
		$defaults = form_state_defaults();

		$this->assertSame('post', $defaults['method']);
		$this->assertSame(['args' => [], 'files' => []], $defaults['build_info']);
		$this->assertFalse($defaults['submitted']);
		$this->assertFalse($defaults['cache']);
	}

	public function testDrupalRetrieveFormCallsTheConstructorWithArgs(): void
	{
		$form_state = ['build_info' => ['args' => ['hello'], 'files' => ['menu' => 'x']]];
		$form_id = __NAMESPACE__ . '\form_test_anachron_test_form_ctor';
		$form = drupal_retrieve_form($form_id, $form_state);
		self::assertSame(['#arg' => 'hello'], $form);
		self::assertSame($form_id, $form_state['build_info']['form_id']);
	}

	public function testDrupalProcessFormBuildsValidatesAndSubmitsSubmittedInput(): void
	{
		$log = $this->formLog();
		$this->formProcessingContainer($log);
		$form = [];
		$form_state = ['method' => 'post', 'process_input' => true, 'no_redirect' => true];
		drupal_process_form('anachron_form', $form, $form_state);
		self::assertSame(['build', 'validate', 'submit'], $log->calls);
		self::assertSame(['#built' => true, '#build_id' => 'build-1'], $form);
		self::assertTrue($form_state['submitted']);
		self::assertTrue($form_state['executed']);
		self::assertSame([], $form_state['values']);
	}

	public function testDrupalProcessFormDeletesTheCachedFormAfterSubmit(): void
	{
		$log = $this->formLog();
		$log->cache = true;
		$this->formProcessingContainer($log);
		$form = [];
		$form_state = ['method' => 'post', 'process_input' => true, 'no_redirect' => true];
		drupal_process_form('anachron_form', $form, $form_state);
		self::assertSame(['build', 'validate', 'submit', 'delete:build-1'], $log->calls);
	}

	public function testDrupalProcessFormDoesNotSubmitAfterAValidationError(): void
	{
		$log = $this->formLog();
		$this->formProcessingContainer($log, true);
		$form = [];
		$form_state = ['method' => 'post', 'process_input' => true, 'no_redirect' => true];
		drupal_process_form('anachron_form', $form, $form_state);
		self::assertSame(['build', 'validate'], $log->calls);
		self::assertFalse($form_state['executed']);
	}

	public function testDrupalProcessFormOnlyBuildsAFormWithoutInput(): void
	{
		$log = $this->formLog();
		$this->formProcessingContainer($log);
		$form = [];
		$form_state = ['method' => 'get', 'process_input' => false, 'no_redirect' => true];
		drupal_process_form('anachron_form', $form, $form_state);
		self::assertSame(['build'], $log->calls);
		self::assertSame(['#built' => true, '#build_id' => 'build-1'], $form);
		self::assertSame([], $form_state['values']);
	}

	public function testFormOptionsFlattenKeepsEveryNestedKey(): void
	{
		$option = new \stdClass();
		$option->option = ['x' => 'X'];
		self::assertSame(
			['a' => 1, 'b' => 1, 'x' => 1],
			form_options_flatten(['a' => 'A', 'g' => ['b' => 'B'], 'o' => $option]),
		);
	}

	public function testFormOptionsFlattenKeepsAKeyWhoseLabelIsAMarkupObject(): void
	{
		self::assertSame(
			['page' => 1],
			form_options_flatten(['page' => new TranslatableMarkup('Basic page')]),
		);
	}

	public function testDrupalRedirectFormDoesNothingWhenRebuilding(): void
	{
		self::assertNull(drupal_redirect_form(['rebuild' => true]));
		self::assertNull(drupal_redirect_form(['redirect' => false]));
		self::assertNull(drupal_redirect_form(['programmed' => true]));
	}

	public function testFormSetClassAddsRequiredAndErrorClasses(): void
	{
		$this->container([]);
		form_set_error('tail_b_name', 'Name is required.');
		$element = ['#required' => true, '#parents' => ['tail_b_name'], '#validated' => true];
		_form_set_class($element, ['form-text']);

		$this->assertSame(['form-text', 'required', 'error'], $element['#attributes']['class']);
	}

	public function testFormExecuteHandlersRunsTheFormLevelHandlersInOrder(): void
	{
		$log = [];
		$form = [
			'#submit' => [
				static function () use (&$log): void {
					$log[] = 'first';
				},
				static function () use (&$log): void {
					$log[] = 'second';
				},
			],
		];
		$form_state = [];

		self::assertTrue(form_execute_handlers('submit', $form, $form_state));
		self::assertSame(['first', 'second'], $log);
	}

	public function testFormExecuteHandlersUsesTheButtonHandlersInPlaceOfTheFormLevelOnes(): void
	{
		$log = [];
		$form = [
			'#validate' => [
				static function () use (&$log): void {
					$log[] = 'form';
				},
			],
		];
		$form_state = [
			'validate_handlers' => [
				static function () use (&$log): void {
					$log[] = 'button';
				},
			],
		];

		self::assertTrue(form_execute_handlers('validate', $form, $form_state));
		self::assertSame(['button'], $log);
	}

	public function testFormClearErrorRemovesTheErrorsSetBefore(): void
	{
		$this->container([]);
		form_clear_error();
		form_set_error('tail_c_name', 'Name is required.');
		self::assertNotEmpty(form_get_errors());

		form_clear_error();

		self::assertNull(form_get_errors());
	}

	public function testFormGetCacheReturnsTheCachedFormForAnAnonymousUser(): void
	{
		$this->container([
			'keyvalue.expirable' => $this->keyValueStore([
				'form' => ['build-1' => ['#title' => 'Cached']],
			]),
			'current_user' => $this->currentUser(true),
		]);
		$form_state = [];

		self::assertSame(['#title' => 'Cached'], form_get_cache('build-1', $form_state));
		self::assertInstanceOf(FormStateInterface::class, $form_state);
	}

	public function testFormGetCacheReturnsNullForAnAuthenticatedUserWithoutAToken(): void
	{
		$this->container([
			'keyvalue.expirable' => $this->keyValueStore([
				'form' => ['build-1' => ['#title' => 'Cached']],
			]),
			'current_user' => $this->currentUser(false),
		]);
		$form_state = [];

		self::assertNull(form_get_cache('build-1', $form_state));
	}

	/**
	 * @param array<string, array<string, mixed>> $collections
	 */
	private function keyValueStore(array $collections): object
	{
		return new class ($collections) {
			public function __construct(private array $collections) {}

			public function get(string $collection): object
			{
				$items = $this->collections[$collection] ?? [];
				return new class ($items) {
					public function __construct(private array $items) {}

					public function get(string $key): mixed
					{
						return $this->items[$key] ?? null;
					}
				};
			}
		};
	}

	private function currentUser(bool $anonymous): AccountProxyInterface
	{
		$user = $this->createMock(AccountProxyInterface::class);
		$user->method('isAnonymous')->willReturn($anonymous);
		return $user;
	}

	public function testFormProcessRadiosExpandsEachOption(): void
	{
		$element = [
			'#options' => ['y' => 'Yes', 'n' => 'No'],
			'#parents' => ['choice'],
			'#default_value' => 'y',
			'#attributes' => [],
		];
		$this->useServicesKeyed(['state' => $this->createMock(StateInterface::class)]);

		$processed = form_process_radios($element);

		$this->assertSame('radio', $processed['y']['#type']);
		$this->assertSame('No', $processed['n']['#title']);
		$this->assertSame('y', $processed['y']['#default_value']);
		$this->assertSame('y', $processed['n']['#default_value']);
		$this->assertLessThan($processed['n']['#weight'], $processed['y']['#weight']);
	}

	public function testFormProcessCheckboxesCheckOnlyValuesSet(): void
	{
		$element = [
			'#options' => [0 => 'Zero', 'a' => 'A'],
			'#value' => ['a' => 'a'],
			'#attributes' => [],
		];

		$processed = form_process_checkboxes($element);

		$this->assertTrue($processed['#tree']);
		$this->assertSame('0', $processed['0']['#return_value']);
		$this->assertNull($processed['0']['#default_value']);
		$this->assertSame('a', $processed['a']['#default_value']);
	}
}

if (!function_exists('form_test_anachron_test_form_ctor')) {
	/**
	 * Form constructor used by drupal_retrieve_form() in the test.
	 */
	function form_test_anachron_test_form_ctor(array $form, array &$form_state, string $arg): array
	{
		return ['#arg' => $arg];
	}
}

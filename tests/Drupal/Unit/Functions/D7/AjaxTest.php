<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Render\ElementInfoManagerInterface;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\AttachmentResponseSubscriber;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class AjaxTest extends TestCase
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
	private function useServices(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		Drupal::setContainer($container);
	}

	private function alterRecorder(): object
	{
		return new class {
			public function alter(mixed ...$args): void {}

			public function hasActiveTheme(): bool
			{
				return true;
			}
		};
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

	private function stackWith(Request $request): RequestStack
	{
		$stack = new RequestStack();
		$stack->push($request);
		return $stack;
	}

	private function useAjaxServices(RequestStack $stack): void
	{
		$subscriber = new class {
			public function drupalSettings(): array
			{
				return [];
			}
		};
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler->method('invokeAll')->willReturn([]);
		$themeManager = $this->createMock(ThemeManagerInterface::class);
		$elements = $this->createMock(ElementInfoManagerInterface::class);
		$elements->method('hasDefinition')->willReturn(true);
		$elements->method('getInfo')->willReturn(['#error' => false, '#commands' => []]);
		$this->useServicesKeyed([
			'request_stack' => $stack,
			'module_handler' => $moduleHandler,
			'plugin.manager.element_info' => $elements,
			'theme.manager' => $themeManager,
			AttachmentResponseSubscriber::class => $subscriber,
		]);
	}

	private function request(
		array $query = [],
		array $post = [],
		array $cookies = [],
		array $server = [],
	): void {
		$this->request = new Request(
			$query,
			$post,
			[],
			$cookies,
			[],
			$server + ['REQUEST_METHOD' => 'GET'],
		);
	}

	public function testAjaxGetFormReturnsTheCachedFormAndThePostedInput(): void
	{
		$this->request([], ['form_build_id' => 'form-abc', 'title' => 'Hi']);
		$cache = new class {
			public function getCache($id, $state)
			{
				$state->setStorage(['cached' => 1]);
				return ['#form_id' => 'anachron_form', '#build_id' => $id];
			}
		};
		$this->container(['form_cache' => $cache]);
		[$form, $ajax_state, $form_id, $form_build_id, $commands] = ajax_get_form();
		self::assertSame(['#form_id' => 'anachron_form', '#build_id' => 'form-abc'], $form);
		self::assertSame('anachron_form', $form_id);
		self::assertSame('form-abc', $form_build_id);
		self::assertSame([], $commands);
		self::assertSame(['cached' => 1], $ajax_state['storage']);
		self::assertSame(['form_build_id' => 'form-abc', 'title' => 'Hi'], $ajax_state['input']);
		self::assertTrue($ajax_state['no_redirect']);
		self::assertSame(
			['copy' => ['#build_id' => true, '#action' => true]],
			$ajax_state['rebuild_info'],
		);
	}

	public function testAjaxCommandsBuildTheirDrupal7Arrays(): void
	{
		$this->assertSame(
			[
				'command' => 'insert',
				'method' => 'replaceWith',
				'selector' => '#a',
				'data' => '<p>x</p>',
				'settings' => ['k' => 1],
			],
			ajax_command_replace('#a', '<p>x</p>', ['k' => 1]),
		);
		$this->assertSame(
			[
				'command' => 'insert',
				'method' => 'html',
				'selector' => '#a',
				'data' => 'h',
				'settings' => null,
			],
			ajax_command_html('#a', 'h'),
		);
		$this->assertSame(
			[
				'command' => 'insert',
				'method' => 'append',
				'selector' => '#a',
				'data' => 'b',
				'settings' => null,
			],
			ajax_command_append('#a', 'b'),
		);
		$this->assertSame(
			[
				'command' => 'insert',
				'method' => 'prepend',
				'selector' => '#a',
				'data' => 'p',
				'settings' => null,
			],
			ajax_command_prepend('#a', 'p'),
		);
	}

	public function testAjaxRemoveChangedAndCssCommands(): void
	{
		$this->assertSame(['command' => 'remove', 'selector' => '#a'], ajax_command_remove('#a'));
		$this->assertSame(
			['command' => 'changed', 'selector' => '#a', 'asterisk' => ''],
			ajax_command_changed('#a'),
		);
		$this->assertSame(
			['command' => 'css', 'selector' => '#a', 'argument' => ['color' => 'red']],
			ajax_command_css('#a', ['color' => 'red']),
		);
	}

	public function testAjaxRenderSendsDrupalSettingsAsASettingsCommandFirst(): void
	{
		$subscriber = new AttachmentResponseSubscriber();
		$subscriber->addAttachments(['drupalSettings' => ['foo' => 1]]);
		$this->useServices([
			'module_handler' => $this->alterRecorder(),
			'theme.manager' => $this->alterRecorder(),
			AttachmentResponseSubscriber::class => $subscriber,
		]);

		$json = json_decode(ajax_render([['command' => 'remove', 'selector' => '#a']]), true);

		$this->assertSame(
			[
				['command' => 'settings', 'merge' => true, 'settings' => ['foo' => 1]],
				['command' => 'remove', 'selector' => '#a'],
			],
			$json,
		);
	}

	public function testAjaxCommandAlertReturnsCommandArray(): void
	{
		self::assertSame(['command' => 'alert', 'text' => 'Saved'], ajax_command_alert('Saved'));
	}

	public function testAjaxCommandInsertDefaultsMethodAndSettings(): void
	{
		self::assertSame(
			[
				'command' => 'insert',
				'method' => null,
				'selector' => '#a',
				'data' => '<p>x</p>',
				'settings' => null,
			],
			ajax_command_insert('#a', '<p>x</p>'),
		);
	}

	public function testAjaxCommandRestripeReturnsSelector(): void
	{
		self::assertSame(
			['command' => 'restripe', 'selector' => 'table.x'],
			ajax_command_restripe('table.x'),
		);
	}

	public function testAjaxCommandInvokeBuildsInvokeCommand(): void
	{
		$this->assertSame(
			[
				'command' => 'invoke',
				'selector' => '#x',
				'method' => 'addClass',
				'arguments' => ['on'],
			],
			ajax_command_invoke('#x', 'addClass', ['on']),
		);
	}

	public function testAjaxCommandAfterBuildsInsertAfterCommand(): void
	{
		$this->assertSame(
			[
				'command' => 'insert',
				'method' => 'after',
				'selector' => '#x',
				'data' => '<p>a</p>',
				'settings' => null,
			],
			ajax_command_after('#x', '<p>a</p>'),
		);
	}

	public function testAjaxDeliverPrintsTheCommandsAsJson(): void
	{
		$this->useAjaxServices($this->stackWith(Request::create('/ajax', 'POST')));

		ob_start();
		ajax_deliver([
			'#type' => 'ajax',
			'#commands' => [['command' => 'invoke', 'selector' => '#x']],
		]);
		$output = ob_get_clean();

		$this->assertSame(
			[['command' => 'invoke', 'selector' => '#x']],
			json_decode($output, true),
		);
	}

	public function testAjaxDeliverWrapsIframeUploadsInATextarea(): void
	{
		$this->useAjaxServices(
			$this->stackWith(Request::create('/ajax', 'POST', ['ajax_iframe_upload' => '1'])),
		);

		ob_start();
		ajax_deliver(['#type' => 'ajax', '#commands' => []]);
		$output = ob_get_clean();

		$this->assertSame('<textarea>[]</textarea>', $output);
	}
}

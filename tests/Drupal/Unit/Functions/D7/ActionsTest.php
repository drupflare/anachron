<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\Component\Plugin\ConfigurableInterface;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Action\ActionBase;
use Drupal\Core\Action\ActionInterface;
use Drupal\Core\Action\ActionManager;
use Drupal\Core\State\StateInterface;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ActionsTest extends TestCase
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
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		Drupal::setContainer($container);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServicesKeyed(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	public function testActionsListMarksConfigurableActionsFromTheirClass(): void
	{
		$manager = $this->createMock(PluginManagerInterface::class);
		$manager->method('getDefinitions')->willReturn([
			'configurable' => [
				'type' => 'node',
				'label' => 'Configurable',
				'class' => ActionsTestConfigurableAction::class,
			],
			'plain' => ['type' => 'user', 'label' => 'Plain', 'class' => ActionBase::class],
		]);
		$this->useServices(['plugin.manager.action' => $manager]);

		$actions = actions_list(true);

		$this->assertTrue($actions['configurable']['configurable']);
		$this->assertFalse($actions['plain']['configurable']);
		$this->assertSame('configurable', $actions['configurable']['callback']);
	}

	public function testSynchronizeAndUpdateBootstrapStatusDoNothing(): void
	{
		$this->assertNull(actions_synchronize());
		$this->assertNull(_system_update_bootstrap_status());
	}

	public function testActionsDoRunsKnownActionsAndReturnsFalseForStoredIds(): void
	{
		$action = $this->createMock(ActionInterface::class);
		$action->method('execute')->willReturn('ran');
		$manager = $this->createMock(ActionManager::class);
		$manager->method('getDefinitions')->willReturn([
			'tail_b_action' => ['label' => 'Tail B', 'type' => 'node', 'configurable' => false],
		]);
		$manager->method('createInstance')->willReturn($action);
		$state = $this->createMock(StateInterface::class);
		$state->method('get')->willReturnArgument(1);
		$this->useServicesKeyed(['plugin.manager.action' => $manager, 'state' => $state]);
		actions_list(true);

		$this->assertSame(
			['tail_b_action' => 'ran', 7 => false],
			actions_do(['tail_b_action', 7], new \stdClass()),
		);
	}

	public function testActionsFunctionLookupFindsAFunctionByHash(): void
	{
		$manager = new class {
			public function getDefinitions()
			{
				return ['anachron_test_action' => ['type' => 'node', 'class' => '']];
			}
		};
		$this->container(['plugin.manager.action' => $manager]);
		actions_list(true);
		self::assertSame(
			'anachron_test_action',
			actions_function_lookup(drupal_hash_base64('anachron_test_action')),
		);
	}
}

abstract class ActionsTestConfigurableAction extends ActionBase implements ConfigurableInterface {}

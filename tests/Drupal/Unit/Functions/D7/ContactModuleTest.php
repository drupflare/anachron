<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

require_once __DIR__ . '/../../../../../src/Drupal/constants/file.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/ranked.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/form.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/variable.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/theme.php';

use Drupal;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\user\UserInterface;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ContactModuleTest extends TestCase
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
	}

	protected function tearDown(): void
	{
		$_SERVER = $this->server;
		drupal_save_session(true);
		LegacyPageState::reset();
		unset(
			$GLOBALS['timers'],
			$_GET['order'],
			$_GET['sort'],
			$_GET['q'],
			$_GET['page'],
			$_POST['form_build_id'],
		);

		\Drupal::unsetContainer();
		parent::tearDown();
	}

	public function testContactPersonalTabDeniesAnonymousSelfAndBlockedAccounts(): void
	{
		$this->container(['current_user' => $this->account(5, ['access user contact forms'])]);
		self::assertFalse(_contact_personal_tab_access($this->account(0, [], true)));
		self::assertFalse(_contact_personal_tab_access($this->account(5)));
		self::assertFalse(_contact_personal_tab_access($this->account(9, [], false, false)));
	}

	public function testContactLoadReturnsFalseForAMissingForm(): void
	{
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->willReturn(null);
		$this->useServices(['entity_type.manager' => $this->entityTypeManager($storage)]);

		$this->assertFalse(contact_load('missing'));
	}

	public function testContactPersonalTabFollowsTheUserPreference(): void
	{
		$userData = new class {
			public function get($module, $uid, $name)
			{
				return true;
			}
		};
		$config = $this->createMock(ConfigFactoryInterface::class);
		$settings = $this->createMock(ImmutableConfig::class);
		$settings->method('get')->willReturn(false);
		$config->method('get')->willReturn($settings);
		$this->container([
			'current_user' => $this->account(5, ['access user contact forms']),
			'user.data' => $userData,
			'config.factory' => $config,
		]);
		self::assertTrue(_contact_personal_tab_access($this->account(9)));
	}

	public function testContactLoadReturnsTheFormInD7Shape(): void
	{
		$form = new class {
			public function id(): string
			{
				return 'feedback';
			}

			public function label(): string
			{
				return 'Website feedback';
			}

			public function getRecipients(): array
			{
				return ['a@example.test', 'b@example.test'];
			}

			public function getReply(): string
			{
				return 'Thanks';
			}

			public function getWeight(): int
			{
				return -1;
			}
		};
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->with('feedback')->willReturn($form);
		$this->useServices([
			'entity_type.manager' => $this->entityTypeManager($storage),
			'config.factory' => $this->configFactory([
				'contact.settings' => ['default_form' => 'feedback'],
			]),
		]);

		$this->assertSame(
			[
				'cid' => 'feedback',
				'category' => 'Website feedback',
				'recipients' => 'a@example.test,b@example.test',
				'reply' => 'Thanks',
				'weight' => -1,
				'selected' => 1,
			],
			contact_load('feedback'),
		);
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

	private function account(
		int $uid,
		array $permissions = [],
		bool $anonymous = false,
		bool $active = true,
	): UserInterface {
		$account = $this->createMock(UserInterface::class);
		$account->method('id')->willReturn($uid);
		$account->method('isAnonymous')->willReturn($anonymous);
		$account->method('isActive')->willReturn($active);
		$account
			->method('hasPermission')
			->willReturnCallback(fn($p) => in_array($p, $permissions, true));
		return $account;
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	/**
	 * @param array<string, array<string, mixed>> $configs
	 */
	private function configFactory(array $configs): ConfigFactoryInterface
	{
		$factory = $this->createMock(ConfigFactoryInterface::class);
		$factory->method('get')->willReturnCallback(function (string $name) use ($configs) {
			$values = $configs[$name] ?? [];
			$config = $this->createMock(ImmutableConfig::class);
			$config->method('get')->willReturnCallback(fn($key = '') => $values[$key] ?? null);
			return $config;
		});
		return $factory;
	}

	private function entityTypeManager(EntityStorageInterface $storage): EntityTypeManagerInterface
	{
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('getStorage')->willReturn($storage);
		return $manager;
	}
}

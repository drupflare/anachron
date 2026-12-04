<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\user\UserInterface;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ProfileModuleTest extends TestCase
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
	}

	public function testProfileUserLoadAddsFieldValuesAsProperties(): void
	{
		$account = $this->profileAccount([
			'uid' => ['base' => true, 'values' => [['value' => 5]]],
			'field_title' => ['values' => [['value' => 'Dr']]],
			'field_tags' => ['cardinality' => -1, 'values' => [['value' => 'a'], ['value' => 'b']]],
			'field_empty' => ['values' => []],
		]);
		profile_user_load([5 => $account]);
		self::assertSame('Dr', $account->field_title);
		self::assertSame(['a', 'b'], $account->field_tags);
		self::assertFalse(property_exists($account, 'uid'));
		self::assertFalse(property_exists($account, 'field_empty'));
	}

	public function testProfileUserLoadKeepsAPropertyTheAccountAlreadyHas(): void
	{
		$account = $this->profileAccount(['field_title' => ['values' => [['value' => 'Dr']]]]);
		$account->field_title = 'Kept';
		profile_user_load([5 => $account]);
		self::assertSame('Kept', $account->field_title);
	}

	public function testProfileUserCategoriesReturnsOneTabPerFieldGroup(): void
	{
		$this->container([
			'config.factory' => $this->configFactory([
				'third_party_settings.field_group' => [
					'group_bio' => ['label' => 'Bio'],
					'group_links' => ['label' => 'Links'],
				],
			]),
		]);
		$tab = fn(string $label): array => [
			'name' => $label,
			'title' => $label,
			'weight' => 3,
			'access callback' => 'profile_category_access',
			'access arguments' => [1, $label],
		];
		self::assertSame([$tab('Bio'), $tab('Links')], profile_user_categories());
	}

	public function testProfileUserCategoriesIsEmptyWithoutFieldGroups(): void
	{
		$this->container(['config.factory' => $this->configFactory([])]);
		self::assertSame([], profile_user_categories());
	}

	public function testProfileCategoryAccessFollowsAdminAndSelfEdit(): void
	{
		$groups = ['third_party_settings.field_group' => ['group_bio' => ['label' => 'Bio']]];
		$this->container([
			'current_user' => $this->account(5, ['administer users']),
			'config.factory' => $this->configFactory($groups),
		]);
		self::assertTrue(profile_category_access($this->account(7), 'Bio'));

		$this->container([
			'current_user' => $this->account(5),
			'config.factory' => $this->configFactory($groups),
		]);
		self::assertTrue(profile_category_access($this->account(5), 'Bio'));
		self::assertFalse(profile_category_access($this->account(7), 'Bio'));
		self::assertFalse(profile_category_access($this->account(5), 'Missing'));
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
	 * @param array<string, array{base?: bool, cardinality?: int, values?: array}> $fields
	 */
	private function profileAccount(array $fields): object
	{
		$definitions = [];
		$lists = [];
		foreach ($fields as $name => $field) {
			$storage = new class ($field) {
				public function __construct(private array $field) {}

				public function isBaseField(): bool
				{
					return $this->field['base'] ?? false;
				}

				public function getCardinality(): int
				{
					return $this->field['cardinality'] ?? 1;
				}

				public function getMainPropertyName(): string
				{
					return 'value';
				}
			};
			$definitions[$name] = new class ($storage) {
				public function __construct(private object $storage) {}

				public function getFieldStorageDefinition(): object
				{
					return $this->storage;
				}
			};
			$lists[$name] = new class ($field['values'] ?? []) {
				public function __construct(private array $values) {}

				public function getValue(): array
				{
					return $this->values;
				}
			};
		}
		return new #[\AllowDynamicProperties] class ($definitions, $lists) {
			public function __construct(private array $definitions, private array $lists) {}

			public function getFieldDefinitions(): array
			{
				return $this->definitions;
			}

			public function get(string $name): object
			{
				return $this->lists[$name];
			}
		};
	}

	private function configFactory(array $values): object
	{
		return new class ($values) {
			public function __construct(private array $values) {}

			public function get($name)
			{
				return new class ($this->values) {
					public function __construct(private array $values) {}

					public function get($key)
					{
						return $this->values[$key] ?? null;
					}
				};
			}
		};
	}
}

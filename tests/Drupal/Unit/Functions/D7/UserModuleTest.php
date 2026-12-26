<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Entity\EntityViewBuilderInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Password\PasswordInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\filter\Entity\FilterFormat;
use Drupal\user\PermissionHandlerInterface;
use Drupal\user\UserInterface;
use Drupal\user\UserStorageInterface;
use Drupflare\Anachron\Drupal\Entity\Role;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Drupal\Core\StringTranslation\TranslationInterface;

require_once __DIR__ . '/../../../../../src/Drupal/constants/bootstrap.php';
// user_login_finalize() is a Drupal 11 function the unit bootstrap does not load.
require_once __DIR__ . '/../../../../../vendor/drupal/core/modules/user/user.module';
// The unit bootstrap does not map the filter module's namespace.
require_once __DIR__ .
	'/../../../../../vendor/drupal/core/modules/filter/src/FilterFormatInterface.php';
require_once __DIR__ .
	'/../../../../../vendor/drupal/core/modules/filter/src/Entity/FilterFormat.php';
// Global functions, because hooks are called by name.
require_once __DIR__ . '/fixtures/hooks.php';

final class UserModuleTest extends TestCase
{
	private string $tempRoot = '';

	protected function tearDown(): void
	{
		$this->tearDownTailFile();
		$this->tearDownTailSite();
	}

	public function testUserLoadMultipleLoadsByIds(): void
	{
		$user = $this->userEntity(3, true);
		$this->container([
			'entity_type.manager' => $this->entityTypeManager([
				'user' => $this->storage([3 => $user]),
			]),
		]);

		self::assertSame([3 => $user], user_load_multiple([3]));
	}

	public function testUserLoginSubmitLogsTheAccountInAndRedirectsToItsPage(): void
	{
		$user = $this->userEntity(3, true);
		$storage = $this->createMock(UserStorageInterface::class);
		$storage->method('load')->willReturn($user);
		$storage->method('loadMultiple')->willReturn([3 => $user]);
		$finalized = class_exists(\Drupal\user\LoginFinalizer::class);
		$storage
			->expects(self::exactly($finalized ? 0 : 1))
			->method('updateLastLoginTimestamp')
			->with($user);
		$current = $this->createMock(AccountProxyInterface::class);
		$current->expects(self::exactly($finalized ? 0 : 1))->method('setAccount')->with($user);
		$stored = [];
		$session = $this->createMock(SessionInterface::class);
		$session
			->expects(self::exactly($finalized ? 0 : 2))
			->method('set')
			->willReturnCallback(static function (string $name, mixed $value) use (&$stored): void {
				$stored[$name] = $value;
			});
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->method('getModuleList')->willReturn([]);
		$handler
			->expects(self::exactly($finalized ? 0 : 1))
			->method('invokeAll')
			->with('user_login', [$user]);
		$time = $this->createMock(TimeInterface::class);
		$time->method('getRequestTime')->willReturn(1000);
		$factory = $this->createMock(LoggerChannelFactoryInterface::class);
		$factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
		// core 11.5 logs in through a final service that does the steps above, so a stand-in
		// records the account it was given
		$finalizer = new class {
			public ?object $account = null;

			public function finalizeLogin(object $account): void
			{
				$this->account = $account;
			}
		};
		$services = $finalized ? [\Drupal\user\LoginFinalizer::class => $finalizer] : [];
		$this->container(
			$services + [
				'entity_type.manager' => $this->entityTypeManager(['user' => $storage]),
				'current_user' => $current,
				'session' => $session,
				'module_handler' => $handler,
				'datetime.time' => $time,
				'logger.factory' => $factory,
			],
		);
		$form_state = ['uid' => 3];

		user_login_submit([], $form_state);

		self::assertSame('user/3', $form_state['redirect']);
		self::assertSame($finalized ? $user : null, $finalizer->account);
		self::assertSame($finalized ? [] : ['uid' => 3, 'check_logged_in' => true], $stored);
	}

	public function testUserLoginSubmitWithAnUnknownUidLogsNobodyIn(): void
	{
		$storage = $this->createMock(UserStorageInterface::class);
		$storage->method('loadMultiple')->willReturn([]);
		$current = $this->createMock(AccountProxyInterface::class);
		$current->expects(self::never())->method('setAccount');
		$this->container([
			'entity_type.manager' => $this->entityTypeManager(['user' => $storage]),
			'current_user' => $current,
		]);
		$form_state = ['uid' => 99];

		user_login_submit([], $form_state);

		self::assertArrayNotHasKey('redirect', $form_state);
		self::assertContains(
			'user_login_submit()',
			array_column(CompatibilityRecord::all(), 'shim'),
		);
	}

	public function testUserRolePermissionsListsGrantedPermissions(): void
	{
		$editor = $this->createMock(Role::class);
		$editor->method('isAdmin')->willReturn(false);
		$editor->method('getPermissions')->willReturn(['access content', 'create article content']);
		$admin = $this->createMock(Role::class);
		$admin->method('isAdmin')->willReturn(true);
		$permissions = $this->createMock(PermissionHandlerInterface::class);
		$permissions
			->method('getPermissions')
			->willReturn(['administer users' => [], 'access content' => []]);
		$this->container([
			'entity_type.manager' => $this->entityTypeManager([
				'user_role' => $this->storage(['editor' => $editor, 'admin' => $admin]),
			]),
			'user.permissions' => $permissions,
		]);

		self::assertSame(
			[
				'editor' => ['access content' => true, 'create article content' => true],
				'admin' => ['administer users' => true, 'access content' => true],
				'gone' => [],
			],
			user_role_permissions(['editor' => 'Editor', 'admin' => 'Admin', 'gone' => 'Gone']),
		);
		self::assertSame([], user_role_permissions([]));
	}

	public function testUserHasRoleChecksTheAccountRoles(): void
	{
		$account = $this->account([], ['editor', 'authenticated']);
		$this->container(['current_user' => $account]);

		self::assertTrue(user_has_role('editor', $account));
		self::assertFalse(user_has_role('administrator', $account));
		self::assertTrue(user_has_role('authenticated'));
	}

	public function testUserViewAccessRules(): void
	{
		$this->container(['current_user' => $this->account([])]);
		self::assertFalse(user_view_access(0));
		self::assertTrue(user_view_access($this->userEntity(7, false)), 'own profile');
		self::assertFalse(user_view_access($this->userEntity(9, true)), 'no profile permission');

		$this->container(['current_user' => $this->account(['access user profiles'])]);
		self::assertTrue(user_view_access($this->userEntity(9, true)));
		self::assertFalse(user_view_access($this->userEntity(9, false)), 'blocked account');

		$this->container(['current_user' => $this->account(['administer users'])]);
		self::assertTrue(user_view_access($this->userEntity(9, false)), 'administer users');
	}

	public function testUserEditAccessDeniesAnonymousAndOthers(): void
	{
		$this->container(['current_user' => $this->account([])]);
		self::assertTrue(user_edit_access($this->account([])));
		self::assertFalse(user_edit_access($this->userEntity(9, true)));

		$anonymous = $this->createMock(AccountInterface::class);
		$anonymous->method('id')->willReturn(0);
		$this->container(['current_user' => $this->account(['administer users'])]);
		self::assertFalse(user_edit_access($anonymous));
	}

	public function testUserSaveCreatesAccountWithPasswordAndRoles(): void
	{
		$user = $this->createMock(UserInterface::class);
		$user->expects($this->once())->method('setUsername')->with('alice');
		$user->expects($this->once())->method('setEmail')->with('alice@example.com');
		$user->expects($this->once())->method('setPassword')->with('hashed');
		$user->expects($this->once())->method('activate');
		$user
			->expects($this->once())
			->method('set')
			->with('roles', ['editor']);
		$user->expects($this->once())->method('save');
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->expects($this->once())->method('create')->with([])->willReturn($user);
		$password = $this->createMock(PasswordInterface::class);
		$password->method('hash')->with('secret')->willReturn('hashed');
		$this->container([
			'password' => $password,
			'entity_type.manager' => $this->entityTypeManager(['user' => $storage]),
		]);

		$saved = user_save((object) ['uid' => 0], [
			'name' => 'alice',
			'mail' => 'alice@example.com',
			'pass' => 'secret',
			'status' => 1,
			'roles' => ['editor' => 'Editor', '2' => 'authenticated'],
		]);

		self::assertSame($user, $saved->getEntity());
	}

	public function testUserSaveHandsTheHooksAStdClassAccount(): void
	{
		$user = $this->createMock(UserInterface::class);
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('create')->willReturn($user);
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler
			->method('invokeAllWith')
			->willReturnCallback(static function (string $hook, callable $callback): void {
				$callback(static fn() => null, __NAMESPACE__ . '\\user_module_test_typed');
			});
		$this->container([
			'entity_type.manager' => $this->entityTypeManager(['user' => $storage]),
			'module_handler' => $handler,
		]);

		self::assertInstanceOf(\stdClass::class, user_save((object) ['uid' => 0]));
		self::assertSame(['presave', 'insert'], $GLOBALS['user_module_test_typed']);
		unset($GLOBALS['user_module_test_typed']);
	}

	public function testUserBuildContentUsesTheDefaultViewMode(): void
	{
		$user = $this->userEntity(7, true);
		$builder = $this->createMock(EntityViewBuilderInterface::class);
		$builder
			->expects($this->once())
			->method('view')
			->with($user, 'default')
			->willReturn(['#theme' => 'user_profile']);
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('getViewBuilder')->with('user')->willReturn($builder);
		$this->container(['entity_type.manager' => $manager]);

		self::assertSame(['#theme' => 'user_profile'], user_build_content($user));
	}

	public function testUserRoleSaveDerivesMachineNameForNewRole(): void
	{
		$created = $this->createMock(Role::class);
		$created->expects($this->once())->method('save');
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->willReturn(null);
		$storage->method('loadMultiple')->willReturn([]);
		$storage
			->expects($this->once())
			->method('create')
			->with(['id' => 'content_editor', 'label' => 'Content Editor', 'weight' => 0])
			->willReturn($created);
		$this->container([
			'entity_type.manager' => $this->entityTypeManager([
				'user_role' => $storage,
			]),
		]);

		$role = (object) ['name' => ' Content Editor '];

		self::assertSame(SAVED_NEW, user_role_save($role));
		self::assertSame('content_editor', $role->rid);
	}

	public function testUserRoleSaveUpdatesExistingRole(): void
	{
		$existing = $this->createMock(Role::class);
		$existing->method('set')->willReturnSelf();
		$existing->expects($this->once())->method('save');
		$this->container([
			'entity_type.manager' => $this->entityTypeManager([
				'user_role' => $this->storage(['editor' => $existing]),
			]),
		]);

		$role = (object) ['rid' => 'editor', 'name' => 'Editor', 'weight' => 3];

		self::assertSame(SAVED_UPDATED, user_role_save($role));
	}

	public function testUpdate7000UserRoleGrantPermissionsGrantsAndSaves(): void
	{
		$role = $this->createMock(\Drupflare\Anachron\Drupal\Entity\Role::class);
		$role->expects($this->exactly(2))->method('grantPermission')->willReturnSelf();
		$role->expects($this->once())->method('save');
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository->method('getEntityTypeFromClass')->willReturn('user_role');
		$this->services([
			'entity_type.manager' => $this->entityTypeManagerTailFile('user_role', [
				'editor' => $role,
			]),
			'entity_type.repository' => $repository,
		]);
		_update_7000_user_role_grant_permissions(
			'editor',
			['access content', 'edit any article content'],
			'node',
		);
	}

	public function testUserModuleInvokeCallsEachModuleHook(): void
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler
			->method('invokeAllWith')
			->willReturnCallback(static function (string $hook, callable $callback): void {
				$callback(
					static fn() => null,
					'Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7\user_module_test_d7tail',
				);
			});
		$this->useServices(['module_handler' => $handler]);

		$edit = [];
		user_module_invoke('insert', $edit, (object) ['uid' => 1], 'account');
		$this->assertSame(['category' => 'account'], $edit);
	}

	public function testUserUidOptionalToArgUsesCurrentUserForPlaceholder(): void
	{
		$account = $this->createMock(AccountInterface::class);
		$account->method('id')->willReturn(7);
		$this->useServices(['current_user' => $account]);

		$this->assertSame(7, user_uid_optional_to_arg('%'));
		$this->assertSame(7, user_uid_optional_to_arg(''));
		$this->assertSame('3', user_uid_optional_to_arg('3'));
	}

	public function testUserCategoriesSortByWeightThenTitle(): void
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler
			->method('invokeAll')
			->willReturn([
				['title' => 'B', 'weight' => 1],
				['title' => 'A', 'weight' => 1],
				['title' => 'C', 'weight' => 0],
			]);
		$this->useServices(['module_handler' => $handler]);

		$this->assertSame(['C', 'A', 'B'], array_column(_user_categories(), 'title'));
	}

	public function testUserCancelAccessNeedsOwnPermissionOrAdmin(): void
	{
		$account = $this->createMock(AccountInterface::class);
		$account->method('id')->willReturn(5);
		$account
			->method('hasPermission')
			->willReturnCallback(fn($permission) => $permission === 'cancel account');
		$this->useServices(['current_user' => $account]);

		$this->assertTrue(user_cancel_access((object) ['uid' => 5]));
		$this->assertFalse(user_cancel_access((object) ['uid' => 9]));
		$this->assertFalse(user_cancel_access((object) ['uid' => 0]));
	}

	public function testUserMailTextUsesTheConfigDefaultUnlessAVariableOverrides(): void
	{
		$config = new class {
			public function get(string $name): object
			{
				return new class {
					public function get(string $key): ?string
					{
						return $key === 'password_reset.subject'
							? 'Reset for [user:display-name]'
							: null;
					}
				};
			}
		};
		$state = new class {
			public function get($name, $default = null)
			{
				return $default;
			}
		};
		$this->container(['state' => $state, 'config.factory' => $config]);
		$this->assertSame(
			'Reset for [user:display-name]',
			_user_mail_text('password_reset_subject', null, [], false),
		);
		$this->assertNull(_user_mail_text('no_such_text', null, [], false));

		$overridden = new class {
			public function get($name, $default = null)
			{
				return $name === 'user_mail_password_reset_subject' ? 'Custom reset' : $default;
			}
		};
		$this->container(['state' => $overridden, 'config.factory' => $config]);
		$this->assertSame(
			'Custom reset',
			_user_mail_text('password_reset_subject', null, [], false),
		);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository->method('getEntityTypeFromClass')->willReturnCallback(
			fn(string $class) => match ($class) {
				Role::class => 'user_role',
				FilterFormat::class => 'filter_format',
				default => 'user',
			},
		);
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler->method('getModuleList')->willReturn([]);
		$services += [
			'entity_type.repository' => $repository,
			'module_handler' => $moduleHandler,
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	private function account(array $permissions, array $roles = []): AccountInterface
	{
		$account = $this->createMock(AccountInterface::class);
		$account->method('id')->willReturn(7);
		$account
			->method('hasPermission')
			->willReturnCallback(fn($p) => in_array($p, $permissions, true));
		$account->method('hasRole')->willReturnCallback(fn($r) => in_array($r, $roles, true));
		$account->method('getRoles')->willReturn($roles);
		return $account;
	}

	private function userEntity(int $uid, bool $active): UserInterface
	{
		$user = $this->createMock(UserInterface::class);
		$user->method('id')->willReturn($uid);
		$user->method('isActive')->willReturn($active);
		return $user;
	}

	private function storage(array $loaded): EntityStorageInterface
	{
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->willReturnCallback(fn($id) => $loaded[$id] ?? null);
		$storage
			->method('loadMultiple')
			->willReturnCallback(
				fn(?array $ids) => $ids === null
					? $loaded
					: array_intersect_key($loaded, array_flip($ids)),
			);
		return $storage;
	}

	private function entityTypeManager(array $storages): EntityTypeManagerInterface
	{
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('hasDefinition')->willReturn(true);
		$manager->method('getStorage')->willReturnCallback(fn($type) => $storages[$type]);
		return $manager;
	}

	protected function tearDownTailFile(): void
	{
		if ($this->tempRoot !== '') {
			@unlink($this->tempRoot . '/config/install/image.style.anachron_tail.yml');
			@rmdir($this->tempRoot . '/config/install');
			@rmdir($this->tempRoot . '/config');
			@rmdir($this->tempRoot);
		}
	}

	/**
	 * @param array<string, object> $services
	 */
	private function services(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
		$services['string_translation'] ??= $this->translation();
		$services['entity_type.repository'] ??= $this->entityTypeRepository();
		$container = $this->createMock(ContainerInterface::class);
		$container
			->method('has')
			->willReturnCallback(static fn(string $id): bool => isset($services[$id]));
		$container
			->method('get')
			->willReturnCallback(
				static fn(string $id): object => $services[$id] ??
					throw new \LogicException('No service ' . $id),
			);
		\Drupal::setContainer($container);
	}

	private function entityTypeRepository(): EntityTypeRepositoryInterface
	{
		$types = [
			'Drupal\image\Entity\ImageStyle' => 'image_style',
			'Drupal\field\Entity\FieldStorageConfig' => 'field_storage_config',
			'Drupflare\Anachron\Drupal\Entity\Role' => 'user_role',
			'Drupal\file\Entity\File' => 'file',
		];
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository
			->method('getEntityTypeFromClass')
			->willReturnCallback(static fn(string $class): string => $types[$class] ?? 'node');
		return $repository;
	}

	private function translation(): TranslationInterface
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translate')
			->willReturnCallback(
				static fn(string $string, array $args = [], array $options = []): string => strtr(
					$string,
					$args,
				),
			);
		return $translation;
	}

	/**
	 * @param array<string, object> $entities
	 */
	private function entityTypeManagerTailFile(string $type, array $entities): object
	{
		$storage = $this->createMock(\Drupal\Core\Entity\EntityStorageInterface::class);
		$storage
			->method('load')
			->willReturnCallback(static fn($id): ?object => $entities[$id] ?? null);
		$storage->method('loadMultiple')->willReturn([]);
		$manager = $this->createMock(\Drupal\Core\Entity\EntityTypeManagerInterface::class);
		$manager->method('getStorage')->with($type)->willReturn($storage);
		return $manager;
	}

	protected function tearDownTailSite(): void
	{
		\Drupal::unsetContainer();
	}

	/**
	 * Registers the given services in a fake container.
	 *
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
		\Drupal::setContainer($container);
	}
}

function user_module_test_d7tail_test_tail_to_arg($arg, $map, $index)
{
	return implode('/', array_slice($map, $index));
}

function user_module_test_d7tail_test_page($value)
{
	return "page:$value";
}

function user_module_test_d7tail_user_insert(&$edit, $account, $category)
{
	$edit['category'] = $category;
}

function user_module_test_typed_user_presave(&$edit, \stdClass $account, $category)
{
	$GLOBALS['user_module_test_typed'][] = 'presave';
}

function user_module_test_typed_user_insert(&$edit, \stdClass $account, $category)
{
	$GLOBALS['user_module_test_typed'][] = 'insert';
}

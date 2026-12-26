<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Database\Query\Condition;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\user\PermissionHandlerInterface;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheCollector;
use Drupflare\Anachron\Drupal\Cache\LegacyTables;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class RoleTableTest extends TestCase
{
	private ?ContainerInterface $previousContainer = null;

	private ?LegacyCacheCollector $collector = null;

	/**
	 * @var MockObject&CacheTagsInvalidatorInterface
	 */
	private MockObject $invalidator;

	/**
	 * @var array<string, array<string, mixed>>
	 */
	private array $permissions = [];

	/**
	 * @var array<string, MockObject&RoleInterface>
	 */
	private array $roles = [];

	/**
	 * @var array<int, MockObject&UserInterface>
	 */
	private array $users = [];

	/**
	 * @var array<string, MockObject&EntityStorageInterface>
	 */
	private array $storages = [];

	protected function setUp(): void
	{
		$this->previousContainer = \Drupal::hasContainer() ? \Drupal::getContainer() : null;
		CompatibilityRecord::reset();
		$this->permissions = [
			'access content' => ['provider' => 'node'],
			'administer users' => ['provider' => 'user'],
		];
		$this->roles = [];
		$this->users = [];
		$this->storages = [
			'user_role' => $this->createMock(ConfigEntityStorageInterface::class),
			'user' => $this->createMock(EntityStorageInterface::class),
		];
		$this->storages['user_role']
			->method('load')
			->willReturnCallback(fn($rid) => $this->roles[$rid] ?? null);
		$this->storages['user_role']
			->method('loadMultiple')
			->willReturnCallback(fn() => $this->roles);
		$this->storages['user']
			->method('load')
			->willReturnCallback(fn($uid) => $this->users[$uid] ?? null);
		$this->storages['user']->method('loadMultiple')->willReturnCallback(fn() => $this->users);

		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager
			->method('getStorage')
			->willReturnCallback(fn(string $type) => $this->storages[$type]);
		$manager->method('getDefinitions')->willReturn([]);
		$modules = $this->createMock(ModuleHandlerInterface::class);
		$modules->method('getModuleList')->willReturn([]);
		$permissions = $this->createMock(PermissionHandlerInterface::class);
		$permissions->method('getPermissions')->willReturn($this->permissions);
		$this->invalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
		$container = $this->createMock(ContainerInterface::class);
		$container
			->method('has')
			->willReturnCallback(
				fn(string $id) => $id === LegacyCacheCollector::class && $this->collector !== null,
			);
		$container->method('get')->willReturnCallback(
			fn(string $id) => match ($id) {
				'entity_type.manager' => $manager,
				'user.permissions' => $permissions,
				'cache_tags.invalidator' => $this->invalidator,
				'module_handler' => $modules,
				LegacyCacheCollector::class => $this->collector,
				default => throw new \LogicException("unexpected service $id"),
			},
		);
		\Drupal::setContainer($container);
	}

	protected function tearDown(): void
	{
		LegacyTables::forget();
		if ($this->previousContainer !== null) {
			\Drupal::setContainer($this->previousContainer);
		}
	}

	public function testReadsAndWritesTagTheLegacyRoleTable(): void
	{
		$this->collector = new LegacyCacheCollector();
		$this->givenRole('editor', 'Editor', 3, []);
		$this->storages['user_role']
			->method('create')
			->willReturn($this->createMock(RoleInterface::class));
		$this->invalidator
			->expects(self::once())
			->method('invalidateTags')
			->with(
				self::callback(
					static fn(array $tags) => in_array('legacy:table:role', $tags, true),
				),
			);

		db_select('role')->fields('role')->execute()->fetchAll();
		db_insert('role')
			->fields(['rid' => 'reviewer', 'name' => 'Reviewer'])
			->execute();

		self::assertContains('legacy:table:role', $this->collector->metadata()->getCacheTags());
	}

	public function testRoleSelectReturnsDrupalSevenRowsForTheCondition(): void
	{
		$this->givenRole('editor', 'Editor', 3, ['access content']);
		$this->givenRole('administrator', 'Administrator', 0, [], true);

		$rows = db_select('role', 'r')
			->fields('r')
			->condition('rid', 'editor')
			->execute()
			->fetchAll();

		self::assertEquals(
			[(object) ['rid' => 'editor', 'name' => 'Editor', 'weight' => 3]],
			$rows,
		);
	}

	public function testRolePermissionSelectReportsTheProviderAndGivesAdministratorEveryPermission(): void
	{
		$this->givenRole('editor', 'Editor', 3, ['access content']);
		$this->givenRole('administrator', 'Administrator', 0, [], true);

		$editor = db_select('role_permission', 'rp')
			->fields('rp')
			->condition('rid', 'editor')
			->execute()
			->fetchAll();
		$admin = db_select('role_permission', 'rp')
			->fields('rp', ['permission'])
			->condition('rid', 'administrator')
			->orderBy('permission')
			->execute()
			->fetchCol();

		self::assertEquals(
			[(object) ['rid' => 'editor', 'permission' => 'access content', 'module' => 'node']],
			$editor,
		);
		self::assertSame(['access content', 'administer users'], $admin);
	}

	public function testRolePermissionInsertGrantsAndDeleteRevokes(): void
	{
		$role = $this->givenRole('editor', 'Editor', 3, ['access content']);

		db_insert('role_permission')
			->fields(['rid' => 'editor', 'permission' => 'administer users', 'module' => 'user'])
			->execute();
		$deleted = db_delete('role_permission')
			->condition('rid', 'editor')
			->condition('permission', 'access content')
			->execute();

		self::assertSame(['administer users'], $role->getPermissions());
		self::assertSame(1, $deleted);
	}

	public function testRolePermissionWritesSaveTheRoleEntity(): void
	{
		$role = $this->givenRole('editor', 'Editor', 3, []);
		$role->expects(self::atLeastOnce())->method('save');

		db_insert('role_permission')
			->fields(['rid' => 'editor', 'permission' => 'access content'])
			->execute();
	}

	public function testUsersRolesSelectLoadsOnlyTheKeyedUser(): void
	{
		$this->givenUser(7, ['editor']);
		$this->givenUser(8, ['administrator']);

		$rows = db_select('users_roles', 'ur')
			->fields('ur')
			->condition('uid', 7)
			->execute()
			->fetchAll();

		self::assertEquals([(object) ['uid' => 7, 'rid' => 'editor']], $rows);
	}

	public function testUsersRolesInsertAndDeleteChangeTheUser(): void
	{
		$this->givenRole('administrator', 'Administrator', 0, [], true);
		$user = $this->givenUser(7, ['editor']);
		$user->expects(self::atLeastOnce())->method('save');

		db_insert('users_roles')
			->fields(['uid' => 7, 'rid' => 'administrator'])
			->execute();
		$deleted = db_delete('users_roles')
			->condition('uid', 7)
			->condition('rid', 'editor')
			->execute();

		self::assertSame(1, $deleted);
		self::assertSame(['administrator'], $user->getRoles(true));
	}

	public function testUsersRolesInsertRefusesAnUnknownRole(): void
	{
		$user = $this->givenUser(7, ['editor']);

		db_insert('users_roles')
			->fields(['uid' => 7, 'rid' => 'ghost'])
			->execute();

		self::assertSame(['editor'], $user->getRoles(true));
		self::assertSame(
			[CompatibilityRecord::REFUSED],
			array_column(CompatibilityRecord::all(), 'outcome'),
		);
	}

	public function testRoleInsertCreatesTheEntityAndRejectsADuplicate(): void
	{
		$created = $this->createMock(RoleInterface::class);
		$created->expects(self::once())->method('save');
		$this->storages['user_role']
			->expects(self::once())
			->method('create')
			->with(['id' => 'reviewer', 'label' => 'Reviewer', 'weight' => 2])
			->willReturn($created);
		$this->givenRole('editor', 'Editor', 3, []);

		db_insert('role')
			->fields(['rid' => 'reviewer', 'name' => 'Reviewer', 'weight' => 2])
			->execute();

		$this->expectException(\RuntimeException::class);
		db_insert('role')
			->fields(['rid' => 'editor', 'name' => 'Editor', 'weight' => 3])
			->execute();
	}

	public function testARawQueryMatchesRoleNamesWithLike(): void
	{
		$this->givenRole('editor', 'Editor', 3, []);
		$this->givenRole('reviewer', 'Reviewer', 4, []);

		$names = db_query('SELECT name FROM {role} WHERE name LIKE :name', [
			':name' => 'edit%',
		])->fetchCol();

		self::assertSame(['Editor'], $names);
	}

	public function testRoleInsertWithoutRidReturnsTheMachineName(): void
	{
		$this->storages['user_role']
			->method('create')
			->willReturn($this->createMock(RoleInterface::class));

		$rid = db_insert('role')
			->fields(['name' => 'Site Reviewer'])
			->execute();

		self::assertSame('site_reviewer', $rid);
	}

	public function testRoleUpdateChangesLabelAndWeight(): void
	{
		$role = $this->givenRole('editor', 'Editor', 3, []);
		$role->expects(self::once())->method('set')->with('label', 'Editors');
		$role->expects(self::once())->method('setWeight')->with(5);
		$role->expects(self::once())->method('save');

		$changed = db_update('role')
			->fields(['name' => 'Editors', 'weight' => 5])
			->condition('rid', 'editor')
			->execute();

		self::assertSame(1, $changed);
	}

	public function testRoleDeleteKeepsTheLockedRoles(): void
	{
		$locked = $this->givenRole('authenticated', 'Authenticated user', 1, []);
		$locked->expects(self::never())->method('delete');

		$deleted = db_delete('role')->condition('rid', 'authenticated')->execute();

		self::assertSame(0, $deleted);
		self::assertSame(
			[CompatibilityRecord::REFUSED],
			array_column(CompatibilityRecord::all(), 'outcome'),
		);
	}

	public function testRawSelectOfAConstantAnswersAnExistenceCheck(): void
	{
		$this->givenRole('editor', 'Editor', 3, ['access content']);

		$found = db_query_range(
			'SELECT 1 FROM {role_permission} WHERE rid = :rid AND permission = :permission',
			0,
			1,
			[':rid' => 'editor', ':permission' => 'access content'],
		)->fetchField();

		self::assertSame(1, $found);
	}

	public function testRawSelectOrdersByATableAliasedColumn(): void
	{
		$this->givenRole('editor', 'Editor', 3, []);
		$this->givenRole('administrator', 'Administrator', 0, [], true);

		$names = array_column(
			db_query('SELECT r.rid, r.name FROM {role} r ORDER BY r.name', [])->fetchAll(),
			'name',
		);

		self::assertSame(['Administrator', 'Editor'], $names);
	}

	public function testRawSelectWithAnInListReadsTheUsersRoles(): void
	{
		$this->givenUser(7, ['editor', 'administrator']);

		$rids = db_query('SELECT rid FROM {users_roles} WHERE uid = :uid AND rid IN (:rids)', [
			':uid' => 7,
			':rids' => ['editor', 'reviewer'],
		])->fetchCol();

		self::assertSame(['editor'], $rids);
	}

	public function testRawDeleteOnRolePermissionRevokesTheMatchingRows(): void
	{
		$role = $this->givenRole('editor', 'Editor', 3, ['access content']);

		$deleted = db_query('DELETE FROM {role_permission} WHERE rid = :rid', [':rid' => 'editor']);

		self::assertSame(1, $deleted->rowCount());
		self::assertSame([], $role->getPermissions());
	}

	public function testOrGroupMatchesAnyOfItsTests(): void
	{
		$this->givenRole('editor', 'Editor', 3, []);
		$this->givenRole('administrator', 'Administrator', 0, [], true);
		$this->givenRole('reviewer', 'Reviewer', 1, []);

		$or = (new Condition('OR'))->condition('rid', 'editor')->condition('rid', 'administrator');
		$rids = db_select('role')
			->fields('role', ['rid'])
			->condition($or)
			->orderBy('rid')
			->execute()
			->fetchCol();

		self::assertSame(['administrator', 'editor'], $rids);
	}

	public function testJoinOnARoleTableThrowsAsItHasNoEquivalent(): void
	{
		$this->expectException(\BadFunctionCallException::class);
		$this->expectExceptionMessage('leftJoin()');

		db_select('role', 'r')->leftJoin('users', 'u', 'u.uid = r.rid');
	}

	public function testRawUpdateOnARoleTableThrowsAsItHasNoEquivalent(): void
	{
		$this->expectException(\BadFunctionCallException::class);

		db_query('UPDATE {role} SET name = :name WHERE rid = :rid', [
			':name' => 'x',
			':rid' => 'editor',
		]);
	}

	/**
	 * Adds a role entity. The admin role reports every permission, as Drupal 11 does.
	 *
	 * @param string[] $permissions
	 *
	 * @return MockObject&RoleInterface
	 */
	private function givenRole(
		string $id,
		string $label,
		int $weight,
		array $permissions,
		bool $admin = false,
	): MockObject {
		$role = $this->createMock(RoleInterface::class);
		$role->method('id')->willReturn($id);
		$role->method('label')->willReturn($label);
		$role->method('getWeight')->willReturn($weight);
		$role->method('isAdmin')->willReturn($admin);
		$role->method('getPermissions')->willReturnCallback(function () use (&$permissions) {
			return $permissions;
		});
		$role
			->method('grantPermission')
			->willReturnCallback(function (string $permission) use (
				&$permissions,
				$role,
			): RoleInterface {
				$permissions[] = $permission;
				return $role;
			});
		$role
			->method('revokePermission')
			->willReturnCallback(function (string $permission) use (
				&$permissions,
				$role,
			): RoleInterface {
				$permissions = array_values(array_diff($permissions, [$permission]));
				return $role;
			});
		$this->roles[$id] = $role;
		return $role;
	}

	/**
	 * Adds a user entity whose roles change as the tests add and remove them.
	 *
	 * @param string[] $rids
	 *
	 * @return MockObject&UserInterface
	 */
	private function givenUser(int $uid, array $rids): MockObject
	{
		$user = $this->createMock(UserInterface::class);
		$user->method('id')->willReturn($uid);
		$user->method('getRoles')->willReturnCallback(function () use (&$rids) {
			return $rids;
		});
		$user
			->method('addRole')
			->willReturnCallback(function (string $rid) use (&$rids, $user): UserInterface {
				$rids[] = $rid;
				return $user;
			});
		$user
			->method('removeRole')
			->willReturnCallback(function (string $rid) use (&$rids, $user): UserInterface {
				$rids = array_values(array_diff($rids, [$rid]));
				return $user;
			});
		$this->users[$uid] = $user;
		return $user;
	}
}

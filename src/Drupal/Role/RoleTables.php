<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Role;

use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * The Drupal 7 role, role_permission and users_roles tables, answered from Drupal 11 role and user entities.
 *
 * Drupal 11 keeps roles in config entities and permissions on the role, so the tables are never
 * created. Reads build Drupal 7 shaped rows from the entities; writes change the entities.
 */
final class RoleTables
{
	public const ROLE = 'role';

	public const ROLE_PERMISSION = 'role_permission';

	public const USERS_ROLES = 'users_roles';

	/**
	 * Tells whether a table name is one of the three role tables.
	 *
	 * @param string $table
	 *   The table name.
	 *
	 * @return bool
	 *   Whether the table is answered from the entities.
	 */
	public static function handles(string $table): bool
	{
		return in_array($table, [self::ROLE, self::ROLE_PERMISSION, self::USERS_ROLES], true);
	}

	/**
	 * The role ID a Drupal 7 role row gets when an insert names none, as its serial did.
	 *
	 * @param string $name
	 *   The role name.
	 *
	 * @return string
	 *   A machine name that no role has yet.
	 */
	public static function machineId(string $name): string
	{
		$storage = self::storage('user_role');
		if (!($storage instanceof ConfigEntityStorageInterface)) {
			throw new \LogicException('The user_role storage is not a config entity storage.');
		}
		return _legacy_role_machine_name($name, $storage);
	}

	/**
	 * Builds the rows a query can match. Equality tests on rid and uid narrow the entities loaded.
	 *
	 * @param string $table
	 *   One of the role tables.
	 * @param RoleTableConditions $where
	 *   The query's tests. The caller still tests each row.
	 *
	 * @return list<array<string, mixed>>
	 *   The rows in Drupal 7 shape.
	 */
	public static function rows(string $table, RoleTableConditions $where): array
	{
		return match ($table) {
			self::ROLE => self::roleRows(self::roleIds($where)),
			self::ROLE_PERMISSION => self::permissionRows(self::roleIds($where)),
			self::USERS_ROLES => self::userRoleRows($where->allowedValues('uid')),
			default => throw self::unknown($table),
		};
	}

	/**
	 * Adds a row. A role ID that is taken throws, as a duplicate key does in Drupal 7.
	 *
	 * @param string $table
	 *   One of the role tables.
	 * @param array<string, mixed> $row
	 *   The row's columns.
	 */
	public static function insert(string $table, array $row): void
	{
		match ($table) {
			self::ROLE => self::insertRole($row),
			self::ROLE_PERMISSION => self::insertPermission($row),
			self::USERS_ROLES => self::insertUserRole($row),
			default => throw self::unknown($table),
		};
	}

	/**
	 * Changes one row. A new role ID on a role row has no Drupal 11 meaning, so it is recorded as refused.
	 *
	 * @param string $table
	 *   One of the role tables.
	 * @param array<string, mixed> $row
	 *   The row as it is now.
	 * @param array<string, mixed> $values
	 *   The columns to change.
	 */
	public static function update(string $table, array $row, array $values): void
	{
		if ($table !== self::ROLE) {
			self::delete($table, $row);
			self::insert($table, array_merge($row, $values));
			return;
		}
		$role = self::role((string) $row['rid']);
		if ($role === null) {
			return;
		}
		if (isset($values['rid']) && (string) $values['rid'] !== (string) $row['rid']) {
			CompatibilityRecord::note(
				'role table',
				CompatibilityRecord::REFUSED,
				'a Drupal 11 role keeps its machine name; rid was not changed',
			);
		}
		if (array_key_exists('name', $values)) {
			$role->set('label', (string) $values['name']);
		}
		if (array_key_exists('weight', $values)) {
			$role->setWeight((int) $values['weight']);
		}
		$role->save();
	}

	/**
	 * Removes one row, and tells whether it was removed.
	 *
	 * The locked roles cannot be deleted in Drupal 11, so they are kept and recorded as refused.
	 *
	 * @param string $table
	 *   One of the role tables.
	 * @param array<string, mixed> $row
	 *   The row to remove.
	 *
	 * @return bool
	 *   Whether the row was removed.
	 */
	public static function delete(string $table, array $row): bool
	{
		$rid = (string) ($row['rid'] ?? '');
		if ($table === self::ROLE) {
			if (
				in_array($rid, [RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID], true)
			) {
				CompatibilityRecord::note(
					'role table',
					CompatibilityRecord::REFUSED,
					"the locked role $rid is kept",
				);
				return false;
			}
			$role = self::role($rid);
			$role?->delete();
			return $role !== null;
		}
		if ($table === self::ROLE_PERMISSION) {
			$role = self::role($rid);
			if ($role === null) {
				return false;
			}
			$role->revokePermission((string) $row['permission']);
			$role->save();
			return true;
		}
		$user = self::user((int) $row['uid']);
		if ($user === null) {
			return false;
		}
		$user->removeRole($rid);
		$user->save();
		return true;
	}

	/**
	 * Builds a row for each role.
	 *
	 * @param list<string>|null $rids
	 *   The role IDs to load, or null for every role.
	 *
	 * @return list<array<string, mixed>>
	 *   The rows, with rid, name and weight.
	 */
	private static function roleRows(?array $rids): array
	{
		$rows = [];
		foreach (self::roles($rids) as $role) {
			$rows[] = [
				'rid' => $role->id(),
				'name' => $role->label(),
				'weight' => $role->getWeight(),
			];
		}
		return $rows;
	}

	/**
	 * Builds a row for each permission of each role.
	 *
	 * An administrator role gets every permission, as Drupal 7 gave it.
	 *
	 * @param list<string>|null $rids
	 *   The role IDs to load, or null for every role.
	 *
	 * @return list<array<string, mixed>>
	 *   The rows, with rid, permission and module.
	 */
	private static function permissionRows(?array $rids): array
	{
		$modules = user_permission_get_modules();
		$all = array_keys(\Drupal::service('user.permissions')->getPermissions());
		$rows = [];
		foreach (self::roles($rids) as $role) {
			$names = $role->isAdmin() ? $all : $role->getPermissions();
			foreach ($names as $name) {
				$rows[] = [
					'rid' => $role->id(),
					'permission' => $name,
					'module' => $modules[$name] ?? '',
				];
			}
		}
		return $rows;
	}

	/**
	 * Builds a row for each role a user has, leaving out the locked roles as Drupal 7 did.
	 *
	 * @param list<mixed>|null $uids
	 *   The user IDs to load, or null for every user.
	 *
	 * @return list<array<string, mixed>>
	 *   The rows, with uid and rid.
	 */
	private static function userRoleRows(?array $uids): array
	{
		$rows = [];
		foreach (self::users($uids) as $user) {
			foreach ($user->getRoles(true) as $rid) {
				$rows[] = ['uid' => (int) $user->id(), 'rid' => $rid];
			}
		}
		return $rows;
	}

	/**
	 * Creates a role from a row.
	 *
	 * @param array<string, mixed> $row
	 *   The row, with rid, and name and weight.
	 */
	private static function insertRole(array $row): void
	{
		$storage = self::storage('user_role');
		$rid = (string) $row['rid'];
		if ($storage->load($rid) !== null) {
			throw new \RuntimeException("Duplicate key: role $rid already exists.");
		}
		$storage
			->create([
				'id' => $rid,
				'label' => (string) ($row['name'] ?? $rid),
				'weight' => (int) ($row['weight'] ?? 0),
			])
			->save();
	}

	/**
	 * Grants a permission to a role from a row.
	 *
	 * A role that does not exist is recorded as refused, because Drupal 7 stored permissions for any role ID.
	 *
	 * @param array<string, mixed> $row
	 *   The row, with rid and permission.
	 */
	private static function insertPermission(array $row): void
	{
		$role = self::role((string) $row['rid']);
		if ($role === null) {
			CompatibilityRecord::note(
				'role_permission table',
				CompatibilityRecord::REFUSED,
				"role {$row['rid']} does not exist; the permission was not granted",
			);
			return;
		}
		$role->grantPermission((string) $row['permission']);
		$role->save();
	}

	/**
	 * Adds a role to a user from a row.
	 *
	 * A user or role that does not exist is recorded as refused, and the user is left as it was.
	 *
	 * @param array<string, mixed> $row
	 *   The row, with uid and rid.
	 */
	private static function insertUserRole(array $row): void
	{
		$user = self::user((int) $row['uid']);
		if ($user === null || self::role((string) $row['rid']) === null) {
			CompatibilityRecord::note(
				'users_roles table',
				CompatibilityRecord::REFUSED,
				"user {$row['uid']} or role {$row['rid']} does not exist; the role was not added",
			);
			return;
		}
		$user->addRole((string) $row['rid']);
		$user->save();
	}

	/**
	 * Loads roles by ID, or every role.
	 *
	 * @param list<string>|null $rids
	 *   The role IDs, or null for every role.
	 *
	 * @return list<RoleInterface>
	 *   The roles.
	 */
	private static function roles(?array $rids): array
	{
		$storage = self::storage('user_role');
		$found =
			$rids === null
				? $storage->loadMultiple()
				: array_map(static fn(string $rid) => $storage->load($rid), $rids);
		$roles = [];
		foreach ($found as $entity) {
			if ($entity instanceof RoleInterface) {
				$roles[] = $entity;
			}
		}
		return $roles;
	}

	/**
	 * Loads users by ID, or every user.
	 *
	 * @param list<mixed>|null $uids
	 *   The user IDs, or null for every user.
	 *
	 * @return list<UserInterface>
	 *   The users.
	 */
	private static function users(?array $uids): array
	{
		$storage = self::storage('user');
		$found =
			$uids === null
				? $storage->loadMultiple()
				: array_map(static fn(mixed $uid) => $storage->load((int) $uid), $uids);
		$users = [];
		foreach ($found as $entity) {
			if ($entity instanceof UserInterface) {
				$users[] = $entity;
			}
		}
		return $users;
	}

	/**
	 * Loads one role.
	 *
	 * @param string $rid
	 *   The role ID.
	 *
	 * @return RoleInterface|null
	 *   The role, or null when it does not exist.
	 */
	private static function role(string $rid): ?RoleInterface
	{
		$role = self::storage('user_role')->load($rid);
		return $role instanceof RoleInterface ? $role : null;
	}

	/**
	 * Loads one user.
	 *
	 * @param int $uid
	 *   The user ID.
	 *
	 * @return UserInterface|null
	 *   The user, or null when it does not exist.
	 */
	private static function user(int $uid): ?UserInterface
	{
		$user = self::storage('user')->load($uid);
		return $user instanceof UserInterface ? $user : null;
	}

	/**
	 * Builds the exception for a table that has no role table handler.
	 *
	 * @param string $table
	 *   The table name.
	 *
	 * @return \LogicException
	 *   The exception to throw.
	 */
	private static function unknown(string $table): \LogicException
	{
		return new \LogicException("$table is not a Drupal 7 role table.");
	}

	/**
	 * The role IDs a query asks for by equality, when it asks for any.
	 *
	 * @param RoleTableConditions $where
	 *   The query's tests.
	 *
	 * @return list<string>|null
	 *   The role IDs, or null when the query does not narrow them.
	 */
	private static function roleIds(RoleTableConditions $where): ?array
	{
		$allowed = $where->allowedValues('rid');
		return $allowed === null ? null : array_map('strval', $allowed);
	}

	/**
	 * Returns the storage for an entity type.
	 *
	 * @param string $entityType
	 *   The entity type ID.
	 *
	 * @return EntityStorageInterface
	 *   The storage.
	 */
	private static function storage(string $entityType): EntityStorageInterface
	{
		return \Drupal::entityTypeManager()->getStorage($entityType);
	}
}

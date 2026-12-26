<?php

declare(strict_types=1);

use Drupal\Core\Session\AccountInterface;
use Drupal\user\RoleInterface;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheCollector;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupflare\Anachron\Drupal\Entity\Role;

function user_access(string $string, AccountInterface|LegacyEntity|null $account = null): bool
{
	$account = LegacyEntity::unwrap($account);
	if ($account === null) {
		$account = \Drupal::currentUser();
		LegacyCacheCollector::current()?->context('user.permissions');
	}
	return $account->hasPermission($string);
}

/**
 * @return array<string, string>
 */
function user_permission_get_modules(): array
{
	$modules = [];
	foreach (\Drupal::service('user.permissions')->getPermissions() as $name => $permission) {
		$modules[$name] = $permission['provider'];
	}
	return $modules;
}

function user_is_anonymous(): bool
{
	LegacyCacheCollector::current()?->context('user.roles:authenticated');
	return \Drupal::currentUser()->isAnonymous();
}

function user_is_logged_in(): bool
{
	LegacyCacheCollector::current()?->context('user.roles:authenticated');
	return \Drupal::currentUser()->isAuthenticated();
}

function user_role_load(string|int $rid): ?RoleInterface
{
	// drupal 7 config names a role by number; the converter records which role each one became
	$rid = (string) $rid;
	if (ctype_digit($rid)) {
		$map =
			[1 => 'anonymous', 2 => 'authenticated'] +
			\Drupal::state()->get('anachron.d7_role_ids', []);
		$rid = $map[$rid] ?? $rid;
	}
	return Role::load($rid);
}

function user_role_load_by_name(string $role_name): RoleInterface|false
{
	$storage = \Drupal::entityTypeManager()->getStorage('user_role');
	$roles = $storage->loadByProperties(['label' => $role_name]);
	return reset($roles);
}

/**
 * The permissions Drupal 7's user module declared, which Drupal 7 code reads for their titles.
 *
 * The list is fixed: asking core for every permission would invoke the hook that asked.
 *
 * @return array<string, array{title: string}>
 */
function user_permission(): array
{
	return [
		'administer permissions' => ['title' => 'Administer permissions'],
		'administer users' => ['title' => 'Administer users'],
		'access user profiles' => ['title' => 'View user profiles'],
		'change own username' => ['title' => 'Change own username'],
		'cancel account' => ['title' => 'Cancel own user account'],
		'select account cancellation method' => [
			'title' => 'Select method for cancelling own account',
		],
	];
}

<?php

/**
 * @file
 * Drupal 7 functions from modules/user.
 */

declare(strict_types=1);

use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\UserSessionRepositoryInterface;
use Drupal\user\UserInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheCollector;
use Drupflare\Anachron\Drupal\Entity\Role;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;

if (!function_exists('user_load_multiple')) {
	/**
	 * Loads users by ID, as Drupal 7's user_load_multiple() did.
	 *
	 * An empty list of IDs loads every user that matches the conditions.
	 *
	 * @param int[] $uids
	 *   The user IDs.
	 * @param array $conditions
	 *   Field conditions.
	 * @param bool $reset
	 *   Whether to reset the entity cache first.
	 *
	 * @return array
	 *   The users keyed by user ID.
	 */
	function user_load_multiple(array $uids = [], array $conditions = [], bool $reset = false)
	{
		return entity_load('user', $uids, $conditions, $reset);
	}
}

if (!function_exists('user_login_submit')) {
	/**
	 * Logs in the account named by the form state's uid, as Drupal 7's user_login_submit() did.
	 *
	 * Drupal 11's user_login_finalize() takes the account and no form state, so the submitted
	 * values do not reach hook_user_login() as they did in Drupal 7.
	 *
	 * @param array $form
	 *   The form.
	 * @param array $form_state
	 *   The form state. Its uid names the account, and its redirect is set to the account's page.
	 */
	function user_login_submit($form, &$form_state)
	{
		$account = user_load($form_state['uid']);
		if (!$account) {
			CompatibilityRecord::note(
				'user_login_submit()',
				CompatibilityRecord::REFUSED,
				'no account for the uid in the form state; nobody was logged in',
			);
			return;
		}
		$form_state['redirect'] = 'user/' . $account->id();
		user_login_finalize($account);
	}
}

if (!function_exists('user_role_permissions')) {
	/**
	 * Returns the permissions of roles, as Drupal 7's user_role_permissions() did.
	 *
	 * An administrator role gets every permission. Drupal 11 reports no permissions for it,
	 * because it bypasses the permission check.
	 *
	 * @param array $roles
	 *   Role IDs as keys, such as a user's roles.
	 *
	 * @return array
	 *   Permission names as keys, with true as the value, for each role ID.
	 */
	function user_role_permissions($roles = [])
	{
		$permissions = [];
		foreach ($roles as $rid => $name) {
			$role = Role::load((string) $rid);
			$names = [];
			if ($role !== null) {
				$names = $role->isAdmin()
					? array_keys(\Drupal::service('user.permissions')->getPermissions())
					: $role->getPermissions();
			}
			$permissions[$rid] = array_fill_keys($names, true);
		}
		return $permissions;
	}
}

if (!function_exists('user_has_role')) {
	/**
	 * Checks whether an account has a role, as Drupal 7's user_has_role() did.
	 *
	 * @param string|int $rid
	 *   The role ID.
	 * @param \Drupal\Core\Session\AccountInterface|null $account
	 *   The account to check. Defaults to the current user.
	 *
	 * @return bool
	 *   Whether the account has the role.
	 */
	function user_has_role($rid, $account = null)
	{
		if ($account === null) {
			$account = \Drupal::currentUser();
			LegacyCacheCollector::current()?->context('user.roles');
		}
		return $account->hasRole((string) $rid);
	}
}

if (!function_exists('user_view_access')) {
	/**
	 * Access callback for viewing a user profile, as Drupal 7's user_view_access() did.
	 *
	 * Anonymous and unknown accounts are denied. Users may view their own profile, and so may
	 * anyone with 'administer users'. Others need 'access user profiles' and an active account.
	 *
	 * @param \Drupal\Core\Session\AccountInterface|int|string $account
	 *   The account, or its user ID.
	 *
	 * @return bool
	 *   Whether the profile may be viewed.
	 */
	function user_view_access($account)
	{
		$account = LegacyEntity::unwrap($account);
		$uid = $account instanceof AccountInterface ? (int) $account->id() : (int) $account;
		if ($uid === 0) {
			return false;
		}
		if ((int) \Drupal::currentUser()->id() === $uid || user_access('administer users')) {
			return true;
		}
		if (!user_access('access user profiles')) {
			return false;
		}
		$loaded = $account instanceof UserInterface ? $account : entity_load('user', $uid);
		return $loaded instanceof UserInterface && $loaded->isActive();
	}
}

if (!function_exists('user_edit_access')) {
	/**
	 * Access callback for editing a user account, as Drupal 7's user_edit_access() did.
	 *
	 * @param \Drupal\Core\Session\AccountInterface $account
	 *   The account being edited.
	 *
	 * @return bool
	 *   Whether the account may be edited. The anonymous account is never editable.
	 */
	function user_edit_access(AccountInterface|LegacyEntity $account)
	{
		$account = LegacyEntity::unwrap($account);
		$uid = (int) $account->id();
		$isSelf = (int) \Drupal::currentUser()->id() === $uid;
		return ($isSelf || user_access('administer users')) && $uid > 0;
	}
}

if (!function_exists('user_save')) {
	/**
	 * Saves a user account, as Drupal 7's user_save() did.
	 *
	 * An account with no user ID is inserted, otherwise the stored account is updated. The
	 * password is hashed with the password service. Roles are given by their D7 keys, and the
	 * anonymous and authenticated roles are implicit in Drupal 11, so they are dropped.
	 *
	 * @param \Drupal\Core\Session\AccountInterface|object $account
	 *   The account, with a uid when it is stored.
	 * @param array $edit
	 *   The values to save, keyed by field name.
	 * @param string $category
	 *   The account settings category, passed to the user hooks.
	 *
	 * @return \Drupflare\Anachron\Drupal\Entity\LegacyEntity
	 *   The saved account, whose `uid`, `name` and `mail` read as values.
	 */
	function user_save($account, array $edit = [], $category = 'account')
	{
		if ($account instanceof LegacyEntity) {
			$account->commit();
		}
		$uid =
			$account instanceof AccountInterface
				? (int) $account->id()
				: (int) ($account->uid ?? 0);
		$storage = \Drupal::entityTypeManager()->getStorage('user');
		$entity = $uid > 0 ? $storage->load($uid) : null;
		$isNew = $entity === null;
		if ($isNew) {
			$entity = $storage->create([]);
		}
		// drupal 7 hooks type the account as stdClass
		$view = LegacyEntity::wrap($entity);
		foreach (module_implements('user_presave') as $module) {
			$hook = $module . '_user_presave';
			$hook($edit, $view, $category);
		}
		if ($view instanceof LegacyEntity) {
			$view->commit();
		}
		if (isset($edit['name'])) {
			$entity->setUsername(trim((string) $edit['name']));
		}
		if (isset($edit['mail'])) {
			$entity->setEmail($edit['mail']);
		}
		if (!empty($edit['pass'])) {
			$entity->setPassword(\Drupal::service('password')->hash(trim((string) $edit['pass'])));
		}
		if (isset($edit['status'])) {
			$edit['status'] ? $entity->activate() : $entity->block();
		}
		if (isset($edit['roles'])) {
			$entity->set('roles', _legacy_user_role_ids($edit['roles']));
		}
		foreach ($edit as $field => $value) {
			if (
				in_array($field, ['name', 'mail', 'pass', 'status', 'roles', 'uid'], true) ||
				!$entity->hasField($field)
			) {
				continue;
			}
			$entity->set($field, $value);
		}
		$entity->save();
		$hook = $isNew ? 'user_insert' : 'user_update';
		foreach (module_implements($hook) as $module) {
			$function = $module . '_' . $hook;
			$function($edit, $view, $category);
		}
		return $view;
	}
}

if (!function_exists('user_build_content')) {
	/**
	 * Builds the profile render array of an account, as Drupal 7's user_build_content() did.
	 *
	 * @param \Drupal\user\UserInterface $account
	 *   The account to build.
	 *
	 * @return array
	 *   The render array for the default view mode.
	 */
	function user_build_content(UserInterface|LegacyEntity $account)
	{
		$account = LegacyEntity::unwrap($account);
		return \Drupal::entityTypeManager()->getViewBuilder('user')->view($account, 'default');
	}
}

if (!function_exists('user_role_save')) {
	/**
	 * Saves a role, as Drupal 7's user_role_save() did.
	 *
	 * A new role gets a machine id made from its name, since Drupal 11 role IDs are machine
	 * names. The id is written back to $role->rid. The weight defaults to one past the heaviest
	 * role.
	 *
	 * @param object $role
	 *   The role, with name, and rid when it exists.
	 *
	 * @return int
	 *   SAVED_NEW or SAVED_UPDATED.
	 */
	function user_role_save($role)
	{
		if (!empty($role->name)) {
			$role->name = trim((string) $role->name);
		}
		$storage = \Drupal::entityTypeManager()->getStorage('user_role');
		if (!isset($role->weight)) {
			$weights = array_map(
				fn($existing) => (int) $existing->get('weight'),
				$storage->loadMultiple(),
			);
			$role->weight = $weights ? max($weights) + 1 : 0;
		}
		$rid = isset($role->rid) && $role->rid !== '' ? (string) $role->rid : null;
		$existing = $rid !== null ? $storage->load($rid) : null;
		if ($existing !== null) {
			$existing->set('label', $role->name)->set('weight', (int) $role->weight)->save();
			return SAVED_UPDATED;
		}
		$id = $rid ?? _legacy_role_machine_name((string) $role->name, $storage);
		$storage
			->create([
				'id' => $id,
				'label' => $role->name,
				'weight' => (int) $role->weight,
			])
			->save();
		$role->rid = $id;
		return SAVED_NEW;
	}
}

if (!function_exists('_update_7000_user_role_grant_permissions')) {
	/**
	 * Grants permissions to a role, as Drupal 7's update helper did.
	 *
	 * Drupal 11 stores role permissions on the role config, so this loads the role and saves it.
	 * The module name Drupal 7 recorded per permission has no Drupal 11 column and is dropped.
	 * A role that does not exist gets nothing, because Drupal 11 has no orphan permission rows.
	 *
	 * @param string|int $rid
	 *   The role id or name.
	 * @param string[] $permissions
	 *   The permission names to grant.
	 * @param string $module
	 *   Unused. Kept for the Drupal 7 signature.
	 */
	function _update_7000_user_role_grant_permissions($rid, array $permissions, $module)
	{
		$role = user_role_load((string) $rid);
		if ($role === null) {
			return;
		}
		foreach ($permissions as $name) {
			$role->grantPermission($name);
		}
		$role->save();
	}
}

if (!function_exists('user_module_invoke')) {
	/**
	 * Calls each module's user_$type hook, as Drupal 7's user_module_invoke() did.
	 *
	 * @param string $type
	 *   The hook suffix, such as 'insert'.
	 * @param array $edit
	 *   The form values, passed by reference.
	 * @param object $account
	 *   The user account.
	 * @param string|null $category
	 *   The category of user information.
	 */
	function user_module_invoke($type, &$edit, $account, $category = null)
	{
		foreach (module_implements('user_' . $type) as $module) {
			$function = $module . '_user_' . $type;
			$function($edit, $account, $category);
		}
	}
}

if (!function_exists('user_uid_optional_to_arg')) {
	/**
	 * Returns the current user's ID for an empty or '%' argument, as Drupal 7 did.
	 *
	 * @param mixed $arg
	 *   The path argument.
	 *
	 * @return mixed
	 *   The current user's ID, or the argument.
	 */
	function user_uid_optional_to_arg($arg)
	{
		return empty($arg) || $arg == '%' ? \Drupal::currentUser()->id() : $arg;
	}
}

if (!function_exists('user_delete_multiple')) {
	/**
	 * Deletes user accounts, as Drupal 7's user_delete_multiple() did.
	 *
	 * The user_delete and entity_delete hooks run for the D7 modules first. The entity storage then
	 * removes the rows, and the sessions of the accounts are dropped. Rows are removed through the
	 * entity storage, not by table name, because Drupal 11 stores users in several tables.
	 *
	 * @param array $uids
	 *   The user IDs.
	 *
	 * @throws \Exception
	 *   Rethrows the error after rolling back.
	 */
	function user_delete_multiple(array $uids)
	{
		if (empty($uids)) {
			return;
		}
		$accounts = user_load_multiple($uids);
		$storage = \Drupal::entityTypeManager()->getStorage('user');
		$transaction = db_transaction();
		try {
			foreach ($accounts as $account) {
				module_invoke_all('user_delete', $account);
				module_invoke_all('entity_delete', $account, 'user');
			}
			$storage->delete($accounts);
			$sessions = \Drupal::service(UserSessionRepositoryInterface::class);
			foreach ($uids as $uid) {
				$sessions->deleteAll((int) $uid);
			}
		} catch (\Exception $e) {
			$transaction->rollBack();
			throw $e;
		}
		$storage->resetCache($uids);
	}
}

if (!function_exists('_user_categories')) {
	/**
	 * Returns the user setting categories sorted by weight, as Drupal 7's _user_categories() did.
	 *
	 * @return array[]
	 *   The categories from hook_user_categories().
	 */
	function _user_categories()
	{
		$categories = module_invoke_all('user_categories');
		usort($categories, static function ($a, $b): int {
			$a = (array) $a + ['weight' => 0, 'title' => ''];
			$b = (array) $b + ['weight' => 0, 'title' => ''];
			if ($a['weight'] != $b['weight']) {
				return $a['weight'] < $b['weight'] ? -1 : 1;
			}
			return $a['title'] < $b['title'] ? -1 : 1;
		});
		return $categories;
	}
}

if (!function_exists('user_preferred_language')) {
	/**
	 * Returns the language a user prefers, as Drupal 7's user_preferred_language() did.
	 *
	 * @param object $account
	 *   The user account.
	 * @param object|null $default
	 *   The language to return when the account has no valid preference.
	 *
	 * @return object
	 *   The language object.
	 */
	function user_preferred_language($account, $default = null)
	{
		$language_list = language_list();
		if (!empty($account->language) && isset($language_list[$account->language])) {
			return $language_list[$account->language];
		}
		return $default ? $default : language_default();
	}
}

if (!function_exists('user_modules_installed')) {
	/**
	 * Grants the permissions of newly installed modules to the admin role, as Drupal 7 did.
	 *
	 * @param string[] $modules
	 *   The installed module names.
	 */
	function user_modules_installed($modules)
	{
		$rid = variable_get('user_admin_role', 0);
		if (!$rid) {
			return;
		}
		$permissions = [];
		foreach ($modules as $module) {
			if ($module_permissions = module_invoke($module, 'permission')) {
				$permissions = array_merge($permissions, array_keys($module_permissions));
			}
		}
		if (!empty($permissions)) {
			user_role_grant_permissions($rid, $permissions);
		}
	}
}

if (!function_exists('user_cancel_access')) {
	/**
	 * Menu access callback for account cancellation, as Drupal 7's user_cancel_access() did.
	 *
	 * @param object $account
	 *   The account to cancel.
	 *
	 * @return bool
	 *   True when the current user may cancel the account. Anonymous accounts are never cancelled.
	 */
	function user_cancel_access($account)
	{
		$uid = (int) (method_exists($account, 'id') ? $account->id() : $account->uid);
		$self = (int) \Drupal::currentUser()->id() === $uid;
		return (($self && user_access('cancel account')) || user_access('administer users')) &&
			$uid > 0;
	}
}

if (!function_exists('user_view')) {
	/**
	 * Builds the render array of a user profile, as Drupal 7's user_view() did.
	 *
	 * The entity view builder renders the fields. The D7 user_view hooks are not called; they read
	 * $account->content, which the Drupal 11 view builder does not expose.
	 *
	 * @param object $account
	 *   The user account.
	 * @param string $view_mode
	 *   The view mode.
	 * @param string|null $langcode
	 *   The language code, or null for the current content language.
	 *
	 * @return array
	 *   A render array.
	 */
	function user_view($account, $view_mode = 'full', $langcode = null)
	{
		if (!isset($langcode)) {
			$langcode = \Drupal::languageManager()
				->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
				->getId();
		}
		$build = \Drupal::entityTypeManager()
			->getViewBuilder('user')
			->view($account, $view_mode, $langcode);
		$build += [
			'#theme' => 'user_profile',
			'#account' => $account,
			'#view_mode' => $view_mode,
			'#language' => $langcode,
		];
		$type = 'user';
		drupal_alter(['user_view', 'entity_view'], $build, $type);
		return $build;
	}
}

if (!function_exists('user_role_delete')) {
	/**
	 * Deletes a role, as Drupal 7's user_role_delete() did.
	 *
	 * @param int|string $role
	 *   The role ID, or the role name for a string that is not a role ID.
	 */
	function user_role_delete($role)
	{
		$role = is_int($role) ? user_role_load((string) $role) : user_role_load_by_name($role);
		if (!$role) {
			return;
		}
		if ($role->id() == variable_get('user_admin_role')) {
			variable_del('user_admin_role');
		}
		$role->delete();
		module_invoke_all('user_role_delete', $role);
	}
}

if (!function_exists('user_multiple_role_edit')) {
	/**
	 * Adds or removes a role for several accounts, as Drupal 7's user_multiple_role_edit() did.
	 *
	 * @param int[] $accounts
	 *   The user IDs.
	 * @param string $operation
	 *   The operation: 'add_role' or 'remove_role'.
	 * @param string $rid
	 *   The role ID.
	 */
	function user_multiple_role_edit($accounts, $operation, $rid)
	{
		$role = user_role_load((string) $rid);
		$role_name = $role ? $role->label() : false;

		switch ($operation) {
			case 'add_role':
				foreach (user_load_multiple($accounts) as $account) {
					$roles = _anachron_d7_account_roles($account);
					if ($account !== false && !isset($roles[$rid])) {
						$roles = $roles + [$rid => $role_name];
						$account->original = clone $account;
						user_save($account, ['roles' => $roles]);
					}
				}
				break;

			case 'remove_role':
				foreach (user_load_multiple($accounts) as $account) {
					$roles = _anachron_d7_account_roles($account);
					if ($account !== false && isset($roles[$rid])) {
						$roles = array_diff($roles, [$rid => $role_name]);
						$account->original = clone $account;
						user_save($account, ['roles' => $roles]);
					}
				}
				break;
		}
	}
}

if (!function_exists('user_validate_mail')) {
	/**
	 * Checks a user's email address, as Drupal 7's user_validate_mail() did.
	 *
	 * @param string $mail
	 *   The email address.
	 *
	 * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
	 *   The error message when the address is empty or invalid, otherwise nothing.
	 */
	function user_validate_mail($mail)
	{
		if (!$mail) {
			return t('You must enter an e-mail address.');
		}
		if (!valid_email_address($mail)) {
			return t('The e-mail address %mail is not valid.', ['%mail' => $mail]);
		}
		return null;
	}
}

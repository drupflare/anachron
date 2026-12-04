<?php

/**
 * @file
 * Drupal 7 functions from modules/profile.
 */

declare(strict_types=1);

if (!function_exists('profile_user_load')) {
	/**
	 * Adds the user field values to each account, as Drupal 7's profile_user_load() added profile values.
	 *
	 * Drupal 11 has no profile table, so every configurable field on the user entity stands for
	 * a profile field. A single-value field sets its main property, and a multi-value field sets
	 * an array of them. A property the account already has is kept, as in Drupal 7.
	 *
	 * @param array $users
	 *   The user objects keyed by user ID.
	 */
	function profile_user_load($users)
	{
		foreach ($users as $account) {
			foreach ($account->getFieldDefinitions() as $name => $definition) {
				$storage = $definition->getFieldStorageDefinition();
				if ($storage->isBaseField() || !empty($account->{$name})) {
					continue;
				}
				$values = array_column(
					$account->get($name)->getValue(),
					$storage->getMainPropertyName(),
				);
				if ($values === []) {
					continue;
				}
				$account->{$name} = $storage->getCardinality() === 1 ? $values[0] : $values;
			}
		}
	}
}

if (!function_exists('profile_user_categories')) {
	/**
	 * Returns one account menu tab per profile category, as Drupal 7's profile_user_categories() did.
	 *
	 * The categories are the field groups on the default user form display, because Drupal 11
	 * has no profile categories and the field group module keeps its groups in that display.
	 * A site without field groups returns an empty list.
	 *
	 * @return array
	 *   Menu item arrays with the category label as name and title.
	 */
	function profile_user_categories()
	{
		$data = [];
		foreach (_anachron_d7_profile_category_labels() as $label) {
			$data[] = [
				'name' => $label,
				'title' => $label,
				'weight' => 3,
				'access callback' => 'profile_category_access',
				'access arguments' => [1, $label],
			];
		}
		return $data;
	}
}

if (!function_exists('profile_category_access')) {
	/**
	 * Tells whether the current user may see a profile category, as Drupal 7's profile_category_access() did.
	 *
	 * Drupal 11 field groups have no hidden visibility, so a category is visible when its group exists.
	 *
	 * @param \Drupal\Core\Session\AccountInterface $account
	 *   The account whose profile is shown.
	 * @param string $category
	 *   The category label.
	 *
	 * @return bool
	 *   True when the category may be shown.
	 */
	function profile_category_access($account, $category)
	{
		if (user_access('administer users') && $account->id() > 0) {
			return true;
		}
		return in_array($category, _anachron_d7_profile_category_labels(), true) &&
			user_edit_access($account);
	}
}

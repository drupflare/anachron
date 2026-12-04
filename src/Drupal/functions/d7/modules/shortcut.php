<?php

/**
 * @file
 * Drupal 7 functions from modules/shortcut.
 */

declare(strict_types=1);

use Drupal\Core\Session\AccountInterface;

if (!function_exists('shortcut_set_load')) {
	/**
	 * Loads a shortcut set with its links, as Drupal 7's shortcut_set_load() did.
	 *
	 * @param string $set_name
	 *   The set name.
	 *
	 * @return object|false
	 *   The set with 'set_name', 'title' and 'links', or false when it does not exist.
	 */
	function shortcut_set_load($set_name)
	{
		$set = \Drupal::entityTypeManager()->getStorage('shortcut_set')->load($set_name);
		return $set ? _anachron_d7_shortcut_set_object($set) : false;
	}
}

if (!function_exists('shortcut_sets')) {
	/**
	 * Returns every shortcut set without its links, as Drupal 7's shortcut_sets() did.
	 *
	 * @return object[]
	 *   Objects with 'set_name' and 'title', keyed by set name.
	 */
	function shortcut_sets()
	{
		$sets = [];
		foreach (\Drupal::entityTypeManager()->getStorage('shortcut_set')->loadMultiple() as $set) {
			$sets[$set->id()] = (object) [
				'set_name' => $set->id(),
				'title' => (string) $set->label(),
			];
		}
		return $sets;
	}
}

if (!function_exists('shortcut_current_displayed_set')) {
	/**
	 * Returns the shortcut set shown to an account, as Drupal 7's did.
	 *
	 * @param object|null $account
	 *   The account, or null for the current user.
	 *
	 * @return object
	 *   The set with 'set_name', 'title' and 'links'.
	 */
	function shortcut_current_displayed_set($account = null)
	{
		static $shortcut_sets = [];
		if (!isset($account)) {
			$account = \Drupal::currentUser();
		} elseif (!($account instanceof AccountInterface)) {
			$account = \Drupal::entityTypeManager()->getStorage('user')->load($account->uid);
		}
		$uid = $account->id();
		if (!isset($shortcut_sets[$uid])) {
			$shortcut_sets[$uid] = _anachron_d7_shortcut_set_object(
				\Drupal::entityTypeManager()
					->getStorage('shortcut_set')
					->getDisplayedToUser($account),
			);
		}
		return $shortcut_sets[$uid];
	}
}

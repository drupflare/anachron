<?php

/**
 * @file
 * Drupal 7 functions from modules/contact.
 */

declare(strict_types=1);

if (!function_exists('_contact_personal_tab_access')) {
	/**
	 * Decides whether the personal contact tab shows for an account, as Drupal 7 did.
	 *
	 * The preference is read from the user.data service (contact/enabled), with the
	 * contact.settings user_default_enabled default, as the Drupal 11 contact module does.
	 *
	 * @param \Drupal\user\UserInterface $account
	 *   The account being contacted.
	 *
	 * @return bool
	 *   True when the current user may use the contact form.
	 */
	function _contact_personal_tab_access($account)
	{
		if ($account->isAnonymous()) {
			return false;
		}

		if (user_access('administer users')) {
			return true;
		}

		if (\Drupal::currentUser()->id() == $account->id()) {
			return false;
		}

		if (!$account->isActive()) {
			return false;
		}

		$enabled = \Drupal::service('user.data')->get('contact', $account->id(), 'enabled');
		if (isset($enabled) && !$enabled) {
			return false;
		}
		if (!isset($enabled) && !\Drupal::config('contact.settings')->get('user_default_enabled')) {
			return false;
		}

		return user_access('access user contact forms');
	}
}

if (!function_exists('contact_load')) {
	/**
	 * Returns a contact form as Drupal 7's contact_load() did.
	 *
	 * Drupal 11 keys contact forms by machine name, so cid is that name. Drupal 7 stored
	 * recipients as a comma-separated string, which is kept here.
	 *
	 * @param string|int $cid
	 *   The machine name of the contact form.
	 *
	 * @return array|false
	 *   The cid, category, recipients, reply, weight and selected values, or false when the form does not exist.
	 */
	function contact_load($cid)
	{
		$form = \Drupal::entityTypeManager()->getStorage('contact_form')->load((string) $cid);
		if ($form === null) {
			return false;
		}
		return [
			'cid' => $form->id(),
			'category' => $form->label(),
			'recipients' => implode(',', $form->getRecipients()),
			'reply' => $form->getReply(),
			'weight' => $form->getWeight(),
			'selected' =>
				(int) (\Drupal::config('contact.settings')->get('default_form') === $form->id()),
		];
	}
}

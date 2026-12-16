<?php

/**
 * @file
 * Drupal 7 functions from includes/session.
 */

declare(strict_types=1);

if (!function_exists('drupal_session_commit')) {
	/**
	 * Saves the session unless drupal_save_session() turned saving off, as Drupal 7 did.
	 */
	function drupal_session_commit()
	{
		if (!drupal_save_session()) {
			return;
		}
		$request = Drupal::requestStack()->getCurrentRequest();
		if ($request !== null && $request->hasSession() && $request->getSession()->isStarted()) {
			Drupal::service('session_manager')->save();
		}
	}
}

if (!function_exists('drupal_save_session')) {
	/**
	 * Sets or reports whether the session is saved, as Drupal 7's drupal_save_session() did.
	 *
	 * The flag is read by drupal_session_commit() and is also set on core's write-safe session
	 * handler, so the save when the request ends is skipped as well.
	 *
	 * @param bool|null $status
	 *   The new flag, or null to read it.
	 *
	 * @return bool
	 *   The flag.
	 */
	function drupal_save_session($status = null)
	{
		static $save_session = true;
		if ($status !== null) {
			$save_session = (bool) $status;
			if (
				Drupal::hasContainer() &&
				Drupal::getContainer()->has('session_handler.write_safe')
			) {
				Drupal::service('session_handler.write_safe')->setSessionWritable($save_session);
			}
		}
		return $save_session;
	}
}

if (!function_exists('drupal_session_regenerate')) {
	/**
	 * Replaces the session ID, as Drupal 7's drupal_session_regenerate() did.
	 *
	 * Uses the Drupal 11 session manager. The Drupal 7 HTTPS cookie copy is not made.
	 */
	function drupal_session_regenerate()
	{
		if (!drupal_save_session()) {
			return;
		}
		\Drupal::service('session_manager')->regenerate();
	}
}

if (!function_exists('drupal_session_start')) {
	/**
	 * Starts the session for this request, as Drupal 7's drupal_session_start() did.
	 *
	 * Command line requests have no session. Drupal 11 keeps session data in the request session.
	 */
	function drupal_session_start()
	{
		if (drupal_is_cli()) {
			return;
		}
		$request = \Drupal::requestStack()->getCurrentRequest();
		if ($request !== null && $request->hasSession() && !$request->getSession()->isStarted()) {
			$request->getSession()->start();
		}
	}
}

if (!function_exists('drupal_session_destroy_uid')) {
	/**
	 * Deletes every session of a user, as Drupal 7's drupal_session_destroy_uid() did.
	 *
	 * Nothing is deleted when drupal_save_session() turned saving off.
	 *
	 * @param int $uid
	 *   The user ID.
	 */
	function drupal_session_destroy_uid($uid)
	{
		if (!drupal_save_session()) {
			return;
		}
		\Drupal::service('session_manager')->delete((int) $uid);
	}
}

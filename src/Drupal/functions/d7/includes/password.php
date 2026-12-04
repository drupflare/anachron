<?php

/**
 * @file
 * Drupal 7 functions from includes/password.
 */

declare(strict_types=1);

if (!function_exists('user_hash_password')) {
	/**
	 * Hashes a password with the Drupal 11 password service, as Drupal 7's user_hash_password() did.
	 *
	 * The hash is the format Drupal 11 checks, not the Drupal 7 "$S$" format. The count is not used;
	 * the password service sets its own cost.
	 *
	 * @param string $password
	 *   The plain text password.
	 * @param int $count_log2
	 *   Not used.
	 *
	 * @return string
	 *   The hash.
	 */
	function user_hash_password($password, $count_log2 = 0)
	{
		return \Drupal::service('password')->hash((string) $password);
	}
}

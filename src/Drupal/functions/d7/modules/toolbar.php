<?php

/**
 * @file
 * Drupal 7 functions from modules/toolbar.
 */

declare(strict_types=1);

if (!function_exists('_toolbar_is_collapsed')) {
	/**
	 * Tells whether the toolbar drawer is collapsed, as Drupal 7's _toolbar_is_collapsed() did.
	 *
	 * Reads the cookie that Drupal 7 wrote. Drupal 11's toolbar keeps this state in the browser,
	 * so the cookie is normally missing and the drawer reads as expanded.
	 *
	 * @return mixed
	 *   The cookie value, or 0 when it is not set.
	 */
	function _toolbar_is_collapsed()
	{
		return \Drupal::request()->cookies->get('Drupal_toolbar_collapsed', 0);
	}
}

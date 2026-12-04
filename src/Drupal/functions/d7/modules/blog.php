<?php

/**
 * @file
 * Drupal 7 functions from modules/blog.
 */

declare(strict_types=1);

if (!function_exists('blog_page_user_access')) {
	/**
	 * Decides whether a user's blog page exists and is visible, as Drupal 7's blog module did.
	 *
	 * @param \Drupal\Core\Session\AccountInterface $account
	 *   The blog owner.
	 *
	 * @return bool
	 *   True when the user is authenticated, may access content, and may create or has posted blogs.
	 */
	function blog_page_user_access($account)
	{
		return $account->id() &&
			user_access('access content') &&
			(user_access('create blog content', $account) ||
				_anachron_d7_blog_post_exists($account));
	}
}

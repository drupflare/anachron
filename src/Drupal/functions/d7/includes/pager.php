<?php

/**
 * @file
 * Drupal 7 functions from includes/pager.
 */

declare(strict_types=1);

if (!function_exists('pager_find_page')) {
	/**
	 * Returns the current page of a pager element, as Drupal 7's pager_find_page() did.
	 *
	 * @param int $element
	 *   The pager element index.
	 *
	 * @return int
	 *   The page number, zero when the request has none.
	 */
	function pager_find_page($element = 0)
	{
		$page = \Drupal::request()->query->get('page', '');
		$page_array = explode(',', $page);
		if (!isset($page_array[$element])) {
			$page_array[$element] = 0;
		}
		return (int) $page_array[$element];
	}
}

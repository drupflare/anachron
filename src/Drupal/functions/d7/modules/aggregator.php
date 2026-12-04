<?php

/**
 * @file
 * Drupal 7 functions from modules/aggregator.
 */

declare(strict_types=1);

if (!function_exists('aggregator_filter_xss')) {
	/**
	 * Filters feed content with the allowed tags of the aggregator module, as Drupal 7 did.
	 *
	 * @param string $value
	 *   The content to filter.
	 *
	 * @return string
	 *   The filtered content.
	 */
	function aggregator_filter_xss($value)
	{
		$tags = variable_get(
			'aggregator_allowed_html_tags',
			'<a> <b> <br> <dd> <dl> <dt> <em> <i> <li> <ol> <p> <strong> <u> <ul>',
		);
		return filter_xss($value, preg_split('/\s+|<|>/', $tags, -1, PREG_SPLIT_NO_EMPTY));
	}
}

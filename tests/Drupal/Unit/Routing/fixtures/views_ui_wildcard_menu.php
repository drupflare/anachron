<?php

/**
 * @file
 * A Drupal 7 views UI item with a wildcard, which Drupal 7 served with any segments after it.
 */

declare(strict_types=1);

function anachron_views_ui_menu()
{
	return [
		'admin/structure/views/nojs/%/%views_ui_cache' => [
			'page callback' => 'anachron_views_ui_ajax_form',
			'page arguments' => [false, 4, 5],
			'access callback' => true,
		],
	];
}

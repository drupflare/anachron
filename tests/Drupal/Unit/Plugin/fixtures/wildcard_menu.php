<?php

/**
 * @file
 * A hook_menu() with one plain item and one that has a wildcard in its path.
 */

declare(strict_types=1);

function wildcard_menu_menu()
{
	return [
		'admin/plain' => ['title' => 'Plain', 'page callback' => 'wildcard_menu_page'],
		'admin/with/%wildcard_type' => [
			'title' => 'Wildcard',
			'page callback' => 'wildcard_menu_page',
		],
	];
}

function wildcard_menu_page()
{
	return '';
}

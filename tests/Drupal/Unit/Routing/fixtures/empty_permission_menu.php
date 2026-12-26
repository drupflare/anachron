<?php

/**
 * @file
 * A menu item whose access argument is an empty permission.
 */

declare(strict_types=1);

function empty_permission_menu_menu(): array
{
	return [
		'nobody' => [
			'title' => 'Nobody',
			'page callback' => 'empty_permission_menu_page',
			'access arguments' => [''],
		],
	];
}

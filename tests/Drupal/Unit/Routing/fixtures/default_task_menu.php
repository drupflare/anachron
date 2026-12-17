<?php

/**
 * @file
 * Menu items from hook_menu(), with a default local task that sets no page callback.
 */

declare(strict_types=1);

function default_task_menu_menu()
{
	return [
		'admin/config/example' => [
			'title' => 'Example',
			'page callback' => 'drupal_get_form',
			'page arguments' => ['default_task_menu_form'],
			'access arguments' => ['administer example'],
			'type' => MENU_NORMAL_ITEM,
		],
		'admin/config/example/settings' => [
			'title' => 'Settings',
			'type' => MENU_DEFAULT_LOCAL_TASK,
		],
		'admin/config/core-parent/settings' => [
			'title' => 'Core settings',
			'type' => MENU_DEFAULT_LOCAL_TASK,
		],
		'orphan' => [
			'title' => 'Orphan',
			'type' => MENU_DEFAULT_LOCAL_TASK,
		],
	];
}

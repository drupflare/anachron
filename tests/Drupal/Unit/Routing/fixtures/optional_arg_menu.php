<?php

/**
 * @file
 * A hook_menu() item whose page callback takes an optional path argument.
 */

declare(strict_types=1);

function optional_arg_menu_menu()
{
	return [
		'optional/switch' => [
			'title' => 'Switch',
			'page callback' => 'optional_arg_menu_page',
			'access callback' => 'optional_arg_menu_access',
			'access arguments' => [2],
			'type' => 0,
		],
	];
}

function optional_arg_menu_page($name = '')
{
	return $name;
}

function optional_arg_menu_access($name)
{
	return true;
}

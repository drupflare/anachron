<?php

/**
 * @file
 * A hook_menu() module, and a second module whose hook_menu_alter() adds an item and changes one.
 */

declare(strict_types=1);

function menu_alter_base_menu()
{
	return [
		'alter/base' => [
			'title' => 'Base',
			'page callback' => 'menu_alter_base_page',
			'access arguments' => ['access content'],
			'type' => MENU_NORMAL_ITEM,
		],
	];
}

function menu_alter_added_menu_alter(array &$items)
{
	$items['alter/added'] = [
		'title' => 'Added',
		'page callback' => 'menu_alter_added_page',
		'access arguments' => ['access content'],
		'type' => MENU_CALLBACK,
	];
	$items['alter/base']['page callback'] = 'menu_alter_altered_page';
}

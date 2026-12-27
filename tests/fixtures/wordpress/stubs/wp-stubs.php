<?php

require_once dirname(__DIR__, 4) . '/src/Php/polyfills.php';

$GLOBALS['anachron_stub_hooks'] = array();

function add_action($hook, $callback, $priority = 10, $accepted = 1)
{
	$GLOBALS['anachron_stub_hooks'][$hook][] = $callback;
	return true;
}

function add_filter($hook, $callback, $priority = 10, $accepted = 1)
{
	return add_action($hook, $callback, $priority, $accepted);
}

function add_menu_page($title, $menu, $capability, $slug, $callback = '', $icon = '', $position = null)
{
	return $slug;
}

function anachron_stub_do($hook)
{
	foreach ($GLOBALS['anachron_stub_hooks'][$hook] ?? array() as $callback) {
		call_user_func($callback);
	}
}

function anachron_stub_apply($hook, $value)
{
	foreach ($GLOBALS['anachron_stub_hooks'][$hook] ?? array() as $callback) {
		$value = call_user_func($callback, $value);
	}
	return $value;
}

<?php

/**
 * @file
 * Hook implementations that the D7 function tests call through the module handler.
 */

declare(strict_types=1);

/**
 * Records the arguments of the hook implementation that the menu regression test calls.
 */
function d7sitetest_d7site_test_hook(array $item): void
{
	$GLOBALS['d7site_hook_calls'][] = $item;
}

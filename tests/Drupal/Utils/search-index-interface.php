<?php

/**
 * @file
 */

declare(strict_types=1);

if (!interface_exists('Drupal\search\SearchIndexInterface', false)) {
	$core = dirname(__DIR__, 3) . '/vendor/drupal/core/modules/search/src/SearchIndexInterface.php';
	require is_file($core) ? $core : __DIR__ . '/SearchIndexInterfaceStub.php';
}

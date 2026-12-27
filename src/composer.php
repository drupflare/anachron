<?php

/**
 * @file
 * What Composer loads besides the PHP polyfills: the files of whichever CMS is running.
 *
 * The Drupal layer defines Drupal 7 names globally, so no other CMS may load it. A Joomla host that
 * boots after Composer requires src/Joomla/bootstrap.php itself.
 */

declare(strict_types=1);

if (class_exists('Drupal')) {
	require_once __DIR__ . '/Drupal/constants.php';
	require_once __DIR__ . '/Drupal/functions.php';
	require_once __DIR__ . '/Drupal/bootstrap.php';
} elseif (defined('_JEXEC') && class_exists('JLoader', false)) {
	require_once __DIR__ . '/Joomla/bootstrap.php';
}

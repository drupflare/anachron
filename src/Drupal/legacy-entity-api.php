<?php

/**
 * @file
 * Autoloads the fallback EntityAPIController when the Entity module has not declared it.
 */

declare(strict_types=1);

// the Entity module declares this class in its own file, so the fallback yields when it is enabled
spl_autoload_register(static function (string $class): void {
	if (
		$class !== 'EntityAPIController' ||
		!\Drupal::hasContainer() ||
		\Drupal::moduleHandler()->moduleExists('entity')
	) {
		return;
	}
	require_once __DIR__ . '/Entity/legacy-entity-api-controller.php';
});

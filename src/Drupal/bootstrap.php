<?php

declare(strict_types=1);

use Drupflare\Anachron\Drupal\LegacyGlobals;
use Drupflare\Anachron\Drupal\Provider;

$GLOBALS['conf']['container_service_providers']['retrofit'] = Provider::class;
LegacyGlobals::ensureBasePath();

spl_autoload_register(function (string $item) {
	if (!\Drupal::hasContainer()) {
		return null;
	}
	static $files = [];
	static $registryFor = null;
	$container = \Drupal::getContainer();
	// enabling a module rebuilds the container, and the new module's files[] classes live only in the new registry
	if ($registryFor !== $container) {
		$registryFor = $container;
		$files = $container->hasParameter('files_autoload_registry')
			? $container->getParameter('files_autoload_registry')
			: [];
	}
	if (isset($files[$item])) {
		include $files[$item];
		return true;
	}
	return null;
});

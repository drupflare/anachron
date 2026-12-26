<?php

declare(strict_types=1);

use Drupal\Core\Path\CurrentPathStack;
use Drupflare\Anachron\Drupal\Routing\HookAdminPaths;

function current_path(): string
{
	$service = \Drupal::service('path.current');
	// drupal 7 answered no leading slash, and '' where a command line run has no request
	return $service instanceof CurrentPathStack &&
		\Drupal::requestStack()->getCurrentRequest() !== null
		? ltrim($service->getPath(), '/')
		: '';
}

function path_is_admin(): bool
{
	return \Drupal::service('router.admin_context')->isAdminRoute();
}

/**
 * @return array{admin: string, non_admin: string}
 */
function path_get_admin_paths(): array
{
	/** @var array{admin: string, non_admin: string}|null $patterns */
	$patterns = &drupal_static(__FUNCTION__);
	if ($patterns === null) {
		$hookAdminPaths = \Drupal::getContainer()->get(HookAdminPaths::class);
		assert($hookAdminPaths instanceof HookAdminPaths);
		$patterns = $hookAdminPaths->get();
	}
	return $patterns;
}

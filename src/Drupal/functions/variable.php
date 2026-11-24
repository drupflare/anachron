<?php

declare(strict_types=1);

use Drupal\Core\Routing\RouteBuilderInterface;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheCollector;

function variable_set(string $name, mixed $value): void
{
	if ($name === 'menu_rebuild_needed') {
		$route_builder = \Drupal::getContainer()->get('router.builder');
		assert($route_builder instanceof RouteBuilderInterface);
		$route_builder->setRebuildNeeded();
	} else {
		\Drupal::state()->set($name, $value);
		LegacyCacheCollector::current()?->invalidate([
			LegacyCacheCollector::tag('legacy:var:', $name),
		]);
	}
}

function variable_del(string $name): void
{
	\Drupal::state()->delete($name);
	LegacyCacheCollector::current()?->invalidate([LegacyCacheCollector::tag('legacy:var:', $name)]);
}

function variable_get(string $name, mixed $default = null): mixed
{
	$collector = LegacyCacheCollector::current();
	$collector?->read([LegacyCacheCollector::tag('legacy:var:', $name)]);
	if (in_array($name, ['site_name', 'site_slogan', 'site_frontpage'], true)) {
		$collector?->read(['config:system.site']);
	}
	return match ($name) {
		'clean_url' => true,
		'site_name' => \Drupal::config('system.site')->get('name') ?? $default,
		'site_slogan' => \Drupal::config('system.site')->get('slogan') ?? $default,
		'site_frontpage' => \Drupal::config('system.site')->get('page.front') ?? $default,
		default => \Drupal::state()->get($name, $default),
	};
}

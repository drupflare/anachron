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
	} elseif ($name === 'theme_default' || $name === 'admin_theme') {
		$key = $name === 'theme_default' ? 'default' : 'admin';
		\Drupal::configFactory()
			->getEditable('system.theme')
			->set($key, anachron_theme_successor((string) $value))
			->save();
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
	// a drupal 7 file may read a variable as it is included, before a container exists
	if (!\Drupal::hasContainer()) {
		return $default;
	}
	$collector = LegacyCacheCollector::current();
	$collector?->read([LegacyCacheCollector::tag('legacy:var:', $name)]);
	if (in_array($name, ['site_name', 'site_slogan', 'site_frontpage'], true)) {
		$collector?->read(['config:system.site']);
	}
	return match ($name) {
		'clean_url' => true,
		'theme_default' => \Drupal::config('system.theme')->get('default') ?: $default,
		'admin_theme' => \Drupal::config('system.theme')->get('admin') ?: $default,
		'site_name' => \Drupal::config('system.site')->get('name') ?? $default,
		'site_slogan' => \Drupal::config('system.site')->get('slogan') ?? $default,
		'site_frontpage' => \Drupal::config('system.site')->get('page.front') ?? $default,
		default => \Drupal::state()->get($name, $default),
	};
}

/**
 * Gives the Drupal 11 theme that took over from a Drupal 7 core theme, or the name unchanged.
 */
function anachron_theme_successor(string $name): string
{
	return ['bartik' => 'olivero', 'garland' => 'stark', 'seven' => 'claro'][$name] ?? $name;
}

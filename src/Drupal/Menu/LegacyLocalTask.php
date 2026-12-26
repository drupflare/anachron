<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Menu;

use Drupal\Core\Menu\LocalTaskDefault;
use Drupal\Core\Routing\RouteMatchInterface;

/**
 * A hook_menu() tab, whose wildcards Drupal 7 filled from the current path by position.
 */
final class LegacyLocalTask extends LocalTaskDefault
{
	public function getRouteParameters(RouteMatchInterface $route_match)
	{
		$parameters = parent::getRouteParameters($route_match);
		$current = $route_match->getRouteObject();
		if ($current === null) {
			return $parameters;
		}
		$from = explode('/', $current->getPath());
		$route = $this->routeProvider()->getRouteByName($this->getRouteName());
		foreach (explode('/', $route->getPath()) as $position => $segment) {
			$name = trim($segment, '{}');
			$source = $from[$position] ?? '';
			if ($name === $segment || isset($parameters[$name]) || !str_starts_with($source, '{')) {
				continue;
			}
			$value = $route_match->getRawParameter(trim($source, '{}'));
			if ($value !== null) {
				$parameters[$name] = $value;
			}
		}
		return $parameters;
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Routing;

use Drupal\Core\Routing\RouteProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Hands a Drupal 7 views UI path to its Drupal 7 route when core has no page there.
 *
 * Drupal 11 core routes admin/structure/views/view/{view}/... for config views, and a Drupal 7
 * view has the same paths, so the view name decides. A static core page, such as
 * admin/structure/views/add, always wins. The router converts the name before any controller runs,
 * so the choice has to be made among the candidate routes, where access checks and enhancers apply.
 */
final class ViewsUiRouteProvider extends RouteProvider
{
	public function getRouteCollectionForRequest(Request $request): RouteCollection
	{
		return self::prune(
			parent::getRouteCollectionForRequest($request),
			$request->getPathInfo(),
			static fn(string $view): bool => \Drupal::entityTypeManager()
				->getStorage('view')
				->load($view) !== null,
		);
	}

	/**
	 * Keeps one side of a core entity route and a Drupal 7 route on the same path.
	 *
	 * @param callable(string): bool $isConfigView
	 */
	public static function prune(
		RouteCollection $routes,
		string $path,
		callable $isConfigView,
	): RouteCollection {
		$legacy = [];
		$core = [];
		$coreStatic = false;
		foreach ($routes->all() as $name => $route) {
			$match = self::match($route, $path);
			if ($match === null) {
				continue;
			}
			if ($route->getOption('module') === 'anachron_views_ui') {
				$legacy[] = $name;
			} elseif (($route->getOption('parameters')['view']['type'] ?? null) === 'entity:view') {
				$core[$name] = $match['view'] ?? '';
			} elseif ($route->getOption('module') === null) {
				$coreStatic = true;
			}
		}
		if ($legacy === []) {
			return $routes;
		}

		$legacyWins = !$coreStatic && ($core === [] || !$isConfigView(reset($core)));
		foreach ($legacyWins ? array_keys($core) : $legacy as $name) {
			$routes->remove($name);
		}
		return $routes;
	}

	/**
	 * @return array<string, string>|null
	 */
	private static function match(Route $route, string $path): ?array
	{
		return preg_match($route->compile()->getRegex(), $path, $matches) === 1 ? $matches : null;
	}
}

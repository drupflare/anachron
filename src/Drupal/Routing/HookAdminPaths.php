<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Routing;

use Drupal\Core\Routing\RouteBuildEvent;
use Drupal\Core\Routing\RoutingEvents;
use Drupal\Core\State\StateInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Routing\RouteCollection;

final class HookAdminPaths implements EventSubscriberInterface
{
	/**
	 * @var array{admin: string, non_admin: string}
	 */
	private array $paths = [
		'admin' => '',
		'non_admin' => '',
	];

	public function __construct(private readonly StateInterface $state) {}

	/**
	 * {@inheritdoc}
	 */
	public static function getSubscribedEvents(): array
	{
		return [
			// Try to set a low priority to ensure that all routes are already added.
			RoutingEvents::ALTER => ['calculate', -1024],
			RoutingEvents::FINISHED => 'store',
		];
	}

	public function calculate(RouteBuildEvent $event): void
	{
		$collection = $event->getRouteCollection();
		$this->markAdminRoutes($collection);

		$admin = [];
		$non_admin = [];
		foreach ($collection->all() as $route) {
			if (!$route->hasOption('_admin_route')) {
				continue;
			}
			$enabled = $route->getOption('_admin_route');
			if ($enabled) {
				$admin[] = $route->getPath();
			} else {
				$non_admin[] = $route->getPath();
			}
		}

		$this->paths = [
			'admin' => implode("\n", $admin),
			'non_admin' => implode("\n", $non_admin),
		];
	}

	/**
	 * Sets `_admin_route` on routes that match the Drupal 7 `hook_admin_paths()` patterns.
	 *
	 * Later patterns win, as they did when Drupal 7 ran the list in order. Only `*` is a wildcard;
	 * a route placeholder such as `{name}` matches as `%`, the way Drupal 7 wrote router paths.
	 */
	private function markAdminRoutes(RouteCollection $collection): void
	{
		$patterns = \Drupal::moduleHandler()->invokeAll('admin_paths');
		\Drupal::moduleHandler()->alter('admin_paths', $patterns);
		foreach ($collection->all() as $route) {
			$path = trim((string) preg_replace('/\{[^}]+\}/', '%', $route->getPath()), '/');
			foreach ($patterns as $pattern => $enabled) {
				$regex = '/^' . str_replace('\*', '.*', preg_quote((string) $pattern, '/')) . '$/';
				if (preg_match($regex, $path) === 1) {
					$route->setOption('_admin_route', (bool) $enabled);
				}
			}
		}
	}

	public function store(): void
	{
		$this->state->set('router.admin_paths', $this->paths);
		$this->paths['admin'] = '';
		$this->paths['non_admin'] = '';
	}

	/**
	 * @return array{admin: string, non_admin: string}
	 */
	public function get(): array
	{
		/** @var array{admin: string, non_admin: string} $paths */
		$paths = $this->state->get('router.admin_paths', ['admin' => '', 'non_admin' => '']);
		return $paths;
	}
}

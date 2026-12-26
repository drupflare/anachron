<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Menu;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Plugin\Discovery\ContainerDerivativeDiscoveryDecorator;
use Drupal\Core\Plugin\Discovery\YamlDiscovery;
use Drupflare\Anachron\Drupal\Plugin\Derivative\LocalTaskDeriver;
use Drupflare\Anachron\Drupal\Plugin\Discovery\InfoHookDeriverDiscovery;

class LocalTaskManager extends \Drupal\Core\Menu\LocalTaskManager
{
	public function getTasksBuild(
		$current_route_name,
		RefinableCacheableDependencyInterface &$cacheability,
	) {
		$build = parent::getTasksBuild($current_route_name, $cacheability);
		// drupal 7 left out a tab whose wildcard the current path could not fill
		foreach ($build as $level => $tabs) {
			foreach ($tabs as $id => $tab) {
				$url = $tab['#link']['url'];
				$route = $this->routeProvider->getRouteByName($url->getRouteName());
				$filled = $url->getRouteParameters() + $route->getDefaults();
				if (array_diff($route->compile()->getPathVariables(), array_keys($filled))) {
					unset($build[$level][$id]);
				}
			}
		}
		return $build;
	}

	protected function getDiscovery()
	{
		if (!isset($this->discovery)) {
			$yaml_discovery = new YamlDiscovery(
				'links.task',
				$this->moduleHandler->getModuleDirectories(),
			);
			$yaml_discovery->addTranslatableProperty('title', 'title_context');
			$info_hook_discovery = new InfoHookDeriverDiscovery(
				$yaml_discovery,
				'hook_menu',
				LocalTaskDeriver::class,
			);
			$this->discovery = new ContainerDerivativeDiscoveryDecorator($info_hook_discovery);
		}
		return $this->discovery;
	}
}

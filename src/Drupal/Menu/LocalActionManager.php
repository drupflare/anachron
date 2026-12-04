<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Menu;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\Discovery\ContainerDerivativeDiscoveryDecorator;
use Drupal\Core\Plugin\Discovery\YamlDiscovery;
use Drupflare\Anachron\Drupal\Plugin\Derivative\LocalActionDeriver;
use Drupflare\Anachron\Drupal\Plugin\Discovery\InfoHookDeriverDiscovery;

class LocalActionManager extends \Drupal\Core\Menu\LocalActionManager
{
	/**
	 * Adds the actions that Drupal 7 hook_menu_local_tasks_alter() added for the route.
	 *
	 * The local task build runs the alter for the route first. The route cache context that
	 * core adds to the actions also covers the Drupal 7 actions, so they are cached per route.
	 */
	public function getActionsForRoute($route_appears)
	{
		\Drupal::service('plugin.manager.menu.local_task')->getLocalTasks($route_appears);
		$links = parent::getActionsForRoute($route_appears);
		$cacheability = CacheableMetadata::createFromRenderArray($links);
		foreach (LegacyLocalTasksAlter::actionsForRoute($route_appears) as $key => $action) {
			$cacheability->addCacheableDependency($action['#access']);
			$links[$key] = $action;
		}
		$cacheability->applyTo($links);
		return $links;
	}

	protected function getDiscovery()
	{
		if (!isset($this->discovery)) {
			$yaml_discovery = new YamlDiscovery(
				'links.action',
				$this->moduleHandler->getModuleDirectories(),
			);
			$yaml_discovery->addTranslatableProperty('title', 'title_context');
			$info_hook_discovery = new InfoHookDeriverDiscovery(
				$yaml_discovery,
				'hook_menu',
				LocalActionDeriver::class,
			);
			$this->discovery = new ContainerDerivativeDiscoveryDecorator($info_hook_discovery);
		}
		return $this->discovery;
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Routing;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupflare\Anachron\Php\PhaseTrace;

final class HookMenuRegistry
{
	private array $definitions;

	public function __construct(
		private readonly ModuleHandlerInterface $moduleHandler,
		private readonly CacheBackendInterface $cacheBackend,
	) {}

	public function get(): array
	{
		if (isset($this->definitions)) {
			return $this->definitions;
		}
		$cache = $this->cacheBackend->get('retrofit.hook_menu_registry');
		if ($cache !== false) {
			$this->definitions = $cache->data;
			return $this->definitions;
		}
		$items = [];
		$owners = [];
		$this->moduleHandler->invokeAllWith('menu', function (callable $hook, string $module) use (
			&$items,
			&$owners,
		) {
			$definitions = PhaseTrace::around(
				"hook_menu $module",
				static function () use ($hook) {
					PhaseTrace::window(true);
					try {
						return $hook();
					} finally {
						PhaseTrace::window(false);
					}
				},
				true,
			);
			foreach ($definitions as $path => $definition) {
				$items[$path] = $definition;
				$owners[$path] = $module;
			}
		});
		$this->alter($items, $owners);
		$this->definitions = [];
		foreach ($items as $path => $definition) {
			$module = $owners[$path];
			$definition['type'] = $definition['type'] ?? MENU_NORMAL_ITEM;
			$definition['route_name'] = $module . '.' . substr(hash('sha256', $path), 0, 25);
			$this->definitions[$module][$path] = $definition;
		}
		$this->cacheBackend->set('retrofit.hook_menu_registry', $this->definitions);
		return $this->definitions;
	}

	/**
	 * Runs each hook_menu_alter() in turn. An item it adds belongs to that module;
	 * a changed item keeps the module that defined it.
	 *
	 * @param array<string, array<string, mixed>> $items
	 * @param array<string, string> $owners
	 */
	private function alter(array &$items, array &$owners): void
	{
		$modules = [];
		$this->moduleHandler->invokeAllWith('menu_alter', static function (
			callable $hook,
			string $module,
		) use (&$modules): void {
			if (function_exists($module . '_menu_alter')) {
				$modules[] = $module;
			}
		});
		foreach (array_unique($modules) as $module) {
			$function = $module . '_menu_alter';
			$function($items);
			foreach (array_keys(array_diff_key($owners, $items)) as $path) {
				unset($owners[$path]);
			}
			foreach (array_keys(array_diff_key($items, $owners)) as $path) {
				$owners[$path] = $module;
			}
		}
	}
}

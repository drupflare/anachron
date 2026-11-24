<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Menu;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Url;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * Calls `hook_menu_local_tasks_alter()` with the arguments each implementation was written for.
 *
 * Drupal 7 passed `(&$data, $router_item, $root_path)` with tabs and actions as lists of
 * `menu_local_task` render arrays. Drupal 11 passes `(&$data, $route_name, $cacheability)` with
 * tabs keyed by plugin id. An implementation whose second parameter is `route_name` or a string
 * is a Drupal 11 one and is called as core calls it. Any other is a Drupal 7 one: it gets the
 * tabs rebuilt in the Drupal 7 shape and its edits are folded back. Tabs it removes are removed,
 * tabs it adds are added with an access check, a changed title or weight is kept. Local actions
 * it adds are not applied, because Drupal 11 builds actions in another manager, and each one is
 * recorded as refused. `LegacyAlterModuleHandler` routes the alter here.
 */
final class LegacyLocalTasksAlter
{
	private const MARK = '#anachron_key';

	/**
	 * @param \Drupal\Core\Extension\ModuleHandlerInterface $handler
	 *   The handler that finds the implementations.
	 * @param callable(string): string $rootPath
	 *   Maps a route name to the Drupal 7 router path, such as `admin/apps/%`.
	 */
	public function __construct(
		private readonly ModuleHandlerInterface $handler,
		private $rootPath,
	) {}

	/**
	 * Runs the `menu_local_tasks` alter, giving each implementation its own arguments.
	 *
	 * @param array<string, mixed> $data
	 *   The Drupal 11 data, edited in place.
	 * @param string $route_name
	 *   The route the tasks are for.
	 * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
	 *   The cacheability the implementations add to.
	 */
	public function run(array &$data, string $route_name, CacheableMetadata $cacheability): void
	{
		$this->handler->invokeAllWith('menu_local_tasks_alter', function (
			callable $hook,
			string $module,
		) use (&$data, $route_name, $cacheability) {
			if (!self::isLegacy($hook)) {
				$hook($data, $route_name, $cacheability);
				return;
			}
			$this->callLegacy($hook, $module, $data, $route_name, $cacheability);
		});
	}

	/**
	 * Tells whether an implementation takes the Drupal 7 arguments.
	 *
	 * @param callable $hook
	 *   The implementation.
	 */
	public static function isLegacy(callable $hook): bool
	{
		$parameters = (new \ReflectionFunction(\Closure::fromCallable($hook)))->getParameters();
		$second = $parameters[1] ?? null;
		if ($second === null) {
			return false;
		}
		$type = $second->getType();
		$named = $type instanceof \ReflectionNamedType ? $type->getName() : '';
		return $second->getName() !== 'route_name' && $named !== 'string';
	}

	/**
	 * Calls one Drupal 7 implementation and folds its edits into the Drupal 11 data.
	 *
	 * @param callable $hook
	 *   The implementation.
	 * @param string $module
	 *   The module that owns it.
	 * @param array<string, mixed> $data
	 *   The Drupal 11 data, edited in place.
	 * @param string $route_name
	 *   The route the tasks are for.
	 * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
	 *   The cacheability to add the access results to.
	 */
	private function callLegacy(
		callable $hook,
		string $module,
		array &$data,
		string $route_name,
		CacheableMetadata $cacheability,
	): void {
		$root_path = ($this->rootPath)($route_name);
		$legacy = self::toLegacyData($data, $root_path);
		$router_item = [
			'path' => $root_path,
			'tab_root' => $root_path,
			'route_name' => $route_name,
		];
		$hook($legacy, $router_item, $root_path);

		$added = count($legacy['actions']['output'] ?? []);
		if ($added > 0) {
			CompatibilityRecord::note(
				'hook_menu_local_tasks_alter',
				CompatibilityRecord::REFUSED,
				"$module added $added local action(s) on $root_path; Drupal 11 builds actions elsewhere",
			);
		}
		$this->foldBack($data, $legacy['tabs'], $module, $cacheability);
	}

	/**
	 * Builds the Drupal 7 data array from the Drupal 11 one.
	 *
	 * @param array<string, mixed> $data
	 *   The Drupal 11 data.
	 * @param string $root_path
	 *   The Drupal 7 router path.
	 *
	 * @return array<string, mixed>
	 *   Tabs by level and an empty action list, as `hook_menu_local_tasks_alter()` received them.
	 */
	private static function toLegacyData(array $data, string $root_path): array
	{
		$legacy = [
			'tabs' => [],
			'actions' => ['count' => 0, 'output' => []],
			'root_path' => $root_path,
		];
		foreach ($data['tabs'] ?? [] as $level => $items) {
			$output = [];
			foreach ($items as $key => $build) {
				$output[] = self::toLegacyTab((string) $key, $build);
			}
			$legacy['tabs'][$level] = ['count' => count($output), 'output' => $output];
		}
		return $legacy;
	}

	/**
	 * Builds one Drupal 7 tab from a Drupal 11 local task render array.
	 *
	 * @param string $key
	 *   The plugin id.
	 * @param array<string, mixed> $build
	 *   The render array.
	 *
	 * @return array<string, mixed>
	 *   The `menu_local_task` render array.
	 */
	private static function toLegacyTab(string $key, array $build): array
	{
		$link = $build['#link'] ?? [];
		$url = $link['url'] ?? null;
		try {
			$href = $url instanceof Url && $url->isRouted() ? $url->getInternalPath() : '';
		} catch (\Throwable) {
			$href = '';
		}
		return [
			'#theme' => 'menu_local_task',
			'#link' => [
				'title' => (string) ($link['title'] ?? ''),
				'href' => $href,
				'path' => $href,
				'localized_options' => $link['localized_options'] ?? [],
			],
			'#active' => (bool) ($build['#active'] ?? false),
			'#weight' => $build['#weight'] ?? 0,
			self::MARK => $key,
		];
	}

	/**
	 * Applies what a Drupal 7 implementation did to the tabs.
	 *
	 * @param array<string, mixed> $data
	 *   The Drupal 11 data, edited in place.
	 * @param array<int|string, array<string, mixed>> $tabs
	 *   The Drupal 7 tabs after the call.
	 * @param string $module
	 *   The module that made the edits.
	 * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
	 *   The cacheability to add access results to.
	 */
	private function foldBack(
		array &$data,
		array $tabs,
		string $module,
		CacheableMetadata $cacheability,
	): void {
		foreach ($data['tabs'] ?? [] as $level => $items) {
			$kept = [];
			foreach ($tabs[$level]['output'] ?? [] as $tab) {
				if (isset($tab[self::MARK])) {
					$kept[$tab[self::MARK]] = $tab;
				}
			}
			foreach (array_keys($items) as $key) {
				if (!isset($kept[$key])) {
					unset($data['tabs'][$level][$key]);
					continue;
				}
				$tab = $kept[$key];
				$data['tabs'][$level][$key]['#weight'] = $tab['#weight'] ?? 0;
				if (isset($tab['#link']['title'], $data['tabs'][$level][$key]['#link'])) {
					$data['tabs'][$level][$key]['#link']['title'] = $tab['#link']['title'];
				}
			}
		}
		foreach ($tabs as $level => $group) {
			foreach ($group['output'] ?? [] as $i => $tab) {
				if (!isset($tab[self::MARK])) {
					$this->addTab(
						$data,
						$level,
						"legacy.$module.$level.$i",
						$tab,
						$module,
						$cacheability,
					);
				}
			}
		}
	}

	/**
	 * Adds a tab that a Drupal 7 implementation created, denied unless access can be decided.
	 *
	 * @param array<string, mixed> $data
	 *   The Drupal 11 data, edited in place.
	 * @param int|string $level
	 *   The tab level.
	 * @param string $key
	 *   The key to store the tab under.
	 * @param array<string, mixed> $tab
	 *   The Drupal 7 tab.
	 * @param string $module
	 *   The module that added it.
	 * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
	 *   The cacheability to add the access result to.
	 */
	private function addTab(
		array &$data,
		int|string $level,
		string $key,
		array $tab,
		string $module,
		CacheableMetadata $cacheability,
	): void {
		$href = (string) ($tab['#link']['href'] ?? ($tab['#link']['path'] ?? ''));
		$access = AccessResult::forbidden('a legacy tab that did not map to a route');
		$url = null;
		if ($href !== '') {
			try {
				$url = Url::fromUserInput('/' . ltrim($href, '/'), [
					'query' => $tab['#link']['localized_options']['query'] ?? [],
				]);
				$access = $url->isRouted() ? $url->access(null, true) : $access;
			} catch (\Throwable) {
				$url = null;
			}
		}
		$cacheability->addCacheableDependency($access);
		if ($url === null || !$access->isAllowed()) {
			CompatibilityRecord::note(
				'hook_menu_local_tasks_alter',
				CompatibilityRecord::REFUSED,
				"$module added a tab for '$href' that is not routed or not accessible",
			);
			return;
		}
		$data['tabs'][$level][$key] = [
			'#theme' => 'menu_local_task',
			'#link' => ['title' => $tab['#link']['title'] ?? '', 'url' => $url],
			'#active' => (bool) ($tab['#active'] ?? false),
			'#weight' => $tab['#weight'] ?? 0,
			'#access' => $access,
		];
		CompatibilityRecord::note(
			'hook_menu_local_tasks_alter',
			CompatibilityRecord::CHANGED,
			"$module added the tab '$href'",
		);
	}
}

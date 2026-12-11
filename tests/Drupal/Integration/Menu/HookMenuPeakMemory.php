<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Menu;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\Extension\ModuleHandler;
use Drupal\Core\Routing\RouteBuildEvent;
use Drupflare\Anachron\Drupal\Menu\LegacyMenu;
use Drupflare\Anachron\Drupal\Routing\HookMenuRegistry;
use Drupflare\Anachron\Drupal\Routing\HookMenuRoutes;
use Symfony\Component\Routing\RouteCollection;

require_once dirname(__DIR__, 3) . '/bootstrap.php';

final class HookMenuPeakMemoryCache extends NullBackend
{
	public function set($cid, $data, $expire = Cache::PERMANENT, array $tags = [])
	{
		// serializes like a database cache, so the write copy is counted
		serialize($data);
	}
}

final class HookMenuPeakMemoryModules extends ModuleHandler
{
	private const MODULES = 5;

	public function __construct() {}

	public function invokeAllWith(string $hook, callable $callback): void
	{
		if ($hook !== 'menu') {
			return;
		}
		for ($m = 0; $m < self::MODULES; $m++) {
			$module = "fake_$m";
			$callback(static fn(): array => HookMenuPeakMemory::definitions($module), $module);
		}
	}
}

/**
 * Peak memory of the hook_menu registry, the routes and the router rebuild on a synthetic registry.
 *
 * Run one scenario per process: php HookMenuPeakMemory.php idle|registry|rebuild|routes.
 * No Test suffix, so the phpunit gate skips it.
 */
final class HookMenuPeakMemory
{
	private const ITEMS = 600;

	public static function definitions(string $module): array
	{
		$items = [];
		for ($i = 0; $i < self::ITEMS; $i++) {
			$path = "$module/item$i";
			$definition = [
				'title' => "Item $i",
				'page callback' => $module . '_page_' . $i % 40,
				'page arguments' => [1, 'value'],
				'access callback' => 'user_access',
				'access arguments' => ['access content'],
				'weight' => $i % 7,
			];
			if ($i % 3 === 0) {
				$path .= '/%node';
			}
			if ($i % 5 === 0) {
				$definition['title callback'] = 'fake_title';
				$definition['title arguments'] = [2];
			}
			$items[$path] = $definition;
		}
		return $items;
	}

	public static function main(string $scenario): void
	{
		$modules = new HookMenuPeakMemoryModules();
		$registry = new HookMenuRegistry($modules, new HookMenuPeakMemoryCache('menu'));
		$count = 0;
		$hash = '';

		if ($scenario === 'registry') {
			$output = $registry->get();
			$peaks = self::peaks();
			foreach ($output as $definitions) {
				$count += count($definitions);
			}
			$hash = md5(serialize($output));
		} elseif ($scenario === 'rebuild') {
			// mirrors the in-memory part of LegacyMenu::rebuild(), without the DB writes
			$callbacks = [];
			foreach ($registry->get() as $module => $definitions) {
				foreach ($definitions as $path => $definition) {
					$definition['module'] = $module;
					// a menu_name skips the menu_links lookup, which needs a database
					$definition['menu_name'] = 'navigation';
					$callbacks[$path] = $definition;
				}
			}
			[$menu] = LegacyMenu::routerBuild($callbacks);
			$peaks = self::peaks();
			$count = count($menu);
			$hash = md5(serialize($menu));
		} elseif ($scenario === 'routes') {
			$collection = new RouteCollection();
			(new HookMenuRoutes($modules, $registry))->onAlterRoutes(
				new RouteBuildEvent($collection),
			);
			$peaks = self::peaks();
			$count = count($collection);
			$lines = [];
			foreach ($collection->all() as $name => $route) {
				$lines[] = serialize([
					$name,
					$route->getPath(),
					$route->getDefaults(),
					$route->getRequirements(),
					$route->getOptions(),
				]);
			}
			$hash = md5(implode("\n", $lines));
		} else {
			$peaks = self::peaks();
		}

		echo json_encode(['scenario' => $scenario, 'items' => $count] + $peaks + ['hash' => $hash]),
			"\n";
	}

	/**
	 * @return array{peak_bytes: int, peak_exact_bytes: int, usage_exact_bytes: int}
	 */
	private static function peaks(): array
	{
		return [
			'peak_bytes' => memory_get_peak_usage(true),
			'peak_exact_bytes' => memory_get_peak_usage(false),
			'usage_exact_bytes' => memory_get_usage(false),
		];
	}
}

HookMenuPeakMemory::main($argv[1] ?? 'routes');

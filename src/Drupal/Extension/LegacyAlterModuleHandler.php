<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleHandler;
use Drupal\Core\Hook\ImplementationList;
use Drupflare\Anachron\Drupal\Field\LegacyFieldTypes;
use Drupflare\Anachron\Drupal\Menu\LegacyLocalTasksAlter;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * The module handler, with the alters whose Drupal 7 and Drupal 11 arguments differ.
 *
 * Only `menu_local_tasks` and `system_info` are routed away and `element_info` gets stubs for the
 * Drupal 7 types Drupal 11 lacks; every other alter is core's. Entity load and access hooks of types
 * Drupal 7 had no such hook for skip procedural functions that only share the name, and the
 * results of an access hook are read as Drupal 11 access results.
 */
class LegacyAlterModuleHandler extends ModuleHandler
{
	/**
	 * The entity types Drupal 7 called a `hook_TYPE_load()` for.
	 */
	private const D7_LOAD_HOOKS = [
		'entity',
		'node',
		'user',
		'comment',
		'taxonomy_term',
		'taxonomy_vocabulary',
		'file',
	];

	/**
	 * The generic entity hooks Drupal 7 called as `hook_entity_presave($entity, $type)`.
	 */
	private const D7_ENTITY_HOOKS = [
		'entity_presave',
		'entity_insert',
		'entity_update',
		'entity_predelete',
		'entity_delete',
	];

	/**
	 * Implementation lists with the kept Drupal 7 functions of aliased modules added, by hook.
	 *
	 * @var array<string, ImplementationList>
	 */
	private array $aliasLists = [];

	/**
	 * True while module files are being included, so a file that invokes a hook cannot re-enter.
	 */
	private bool $includingModuleFiles = false;

	/**
	 * Clears the implementation cache, including the alias lists.
	 */
	public function resetImplementations()
	{
		$this->aliasLists = [];
		parent::resetImplementations();
	}

	/**
	 * Adds the kept Drupal 7 implementations of aliased modules to a hook's implementation list.
	 *
	 * A module in ModuleAliases::TABLE has its colliding functions renamed, so core finds those.
	 * Its other implementations keep the Drupal 7 name, and core does not look for that name.
	 *
	 * @param string $hook
	 *   The hook name.
	 */
	protected function getHookImplementationList(string $hook): ImplementationList
	{
		if (!isset($this->hookImplementationLists[$hook])) {
			$this->includeModuleFiles();
		}
		if (!ModuleAliases::enabled()) {
			return parent::getHookImplementationList($hook);
		}
		if (isset($this->aliasLists[$hook])) {
			return $this->aliasLists[$hook];
		}
		$list = parent::getHookImplementationList($hook);
		$listeners = $list->listeners;
		$modules = $list->modules;
		foreach (ModuleAliases::TABLE as $legacy => $module) {
			if (!$this->moduleExists($module) || in_array($module, $modules, true)) {
				continue;
			}
			$function = ModuleAliases::keptImplementation(
				$legacy,
				$hook,
				$this->root . '/' . $this->getModule($module)->getPath(),
			);
			if ($function !== null) {
				$listeners[] = $function;
				$modules[] = $module;
			}
		}
		return $this->aliasLists[$hook] = new ImplementationList($listeners, $modules);
	}

	/**
	 * Alters data, giving legacy local task implementations the Drupal 7 arguments.
	 *
	 * @param string|string[] $type
	 *   The alter type.
	 * @param mixed $data
	 *   The data to alter.
	 * @param mixed $context1
	 *   The first context argument.
	 * @param mixed $context2
	 *   The second context argument.
	 */
	public function alter($type, &$data, &$context1 = null, &$context2 = null)
	{
		if (
			$type === 'menu_local_tasks' &&
			is_array($data) &&
			$context2 instanceof CacheableMetadata
		) {
			(new LegacyLocalTasksAlter($this, self::rootPath(...)))->run(
				$data,
				(string) $context1,
				$context2,
			);
			return;
		}
		if ($type === 'system_info' && is_array($data) && $context1 instanceof Extension) {
			LegacySystemInfoAlter::run($this, $data, $context1, (string) $context2);
			return;
		}
		if ($type === 'element_info' && is_array($data)) {
			$stubbed = LegacyElementInfoTypes::stub($data);
			try {
				parent::alter($type, $data, $context1, $context2);
			} finally {
				LegacyElementInfoTypes::drop($data, $stubbed);
			}
			return;
		}
		if (
			is_array($data) &&
			in_array($type, ['field_formatter_info', 'field_widget_info'], true)
		) {
			$stubbed = self::stubFieldTypes($data);
			try {
				parent::alter($type, $data, $context1, $context2);
			} finally {
				foreach ($stubbed as $id) {
					unset($data[$id]['field types']);
				}
			}
			return;
		}
		parent::alter($type, $data, $context1, $context2);
	}

	/**
	 * Gives each plugin definition the Drupal 7 `field types` key an alter reads.
	 *
	 * Core's definitions list `field_types`, and a Drupal 7 alter such as File Entity's loops every
	 * formatter and calls `in_array('image', $formatter['field types'])`.
	 *
	 * @param array<string, mixed> $definitions
	 *   The plugin definitions, keyed by plugin ID.
	 * @return string[]
	 *   The IDs that were given the key.
	 */
	private static function stubFieldTypes(array &$definitions): array
	{
		$stubbed = [];
		foreach ($definitions as $id => &$definition) {
			if (is_array($definition) && !array_key_exists('field types', $definition)) {
				$definition['field types'] = array_map(
					LegacyFieldTypes::strip(...),
					$definition['field_types'] ?? [],
				);
				$stubbed[] = $id;
			}
		}
		return $stubbed;
	}

	/**
	 * Invokes a hook, skipping procedural functions that only share its name.
	 *
	 * Drupal 11 calls `MODULE_TYPE_load($entities)` for every entity type, config ones included.
	 * A Drupal 7 module can own a function by that name for another reason (Features'
	 * `features_filter_format_load($name)` is a loader helper), and calling it with an array of
	 * entities is a fatal. Drupal 7 had a load hook for the types in `D7_LOAD_HOOKS` only, so a
	 * procedural implementation of any other type's hook is skipped and recorded.
	 *
	 * @param string $hook
	 *   The hook name.
	 * @param callable $callback
	 *   Receives each implementation and its module.
	 */
	public function invokeAllWith(string $hook, callable $callback): void
	{
		if (str_ends_with($hook, '_access')) {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				$callback($this->guardAccessListener($hook, $listener), $module);
			}
			return;
		}
		if (in_array($hook, self::D7_ENTITY_HOOKS, true)) {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				$callback(self::withEntityType($listener), $module);
			}
			return;
		}
		if (!$this->isLoadHookWithoutDrupalSeven($hook)) {
			parent::invokeAllWith($hook, $callback);
			return;
		}
		foreach (
			$this->getHookImplementationList($hook)->iterateByModule()
			as $module => $listener
		) {
			if (is_string($listener)) {
				CompatibilityRecord::note(
					'entity load hook',
					CompatibilityRecord::REFUSED,
					"$listener skipped: Drupal 7 had no $hook hook",
				);
				continue;
			}
			$callback($listener, $module);
		}
	}

	/**
	 * Invokes a hook and reads the results of an access hook as access results.
	 *
	 * Drupal 7's `hook_node_access()` answered `allow`, `deny` or `ignore` strings, and a Drupal 11
	 * caller combines the results with `orIf()`, which fatals on anything else. The strings map to
	 * allowed, forbidden and neutral. Any other value is no opinion, and is recorded.
	 *
	 * @param string $hook
	 *   The hook name.
	 * @param array<int, mixed> $args
	 *   The arguments.
	 */
	public function invokeAll($hook, array $args = [])
	{
		$results = parent::invokeAll($hook, $args);
		if (!str_ends_with($hook, '_access')) {
			return $results;
		}
		return array_map(function (mixed $result) use ($hook) {
			if ($result instanceof AccessResultInterface) {
				return $result;
			}
			return match ($result) {
				'allow' => AccessResult::allowed(),
				'deny' => AccessResult::forbidden(),
				default => $this->noOpinion($hook, $result),
			};
		}, $results);
	}

	/**
	 * Passes the entity type ID as the second argument to a procedural implementation that takes it.
	 *
	 * Drupal 11 passes the entity alone, and a Drupal 7 implementation with two required
	 * parameters would be an ArgumentCountError.
	 */
	private static function withEntityType(mixed $listener): mixed
	{
		if (!is_string($listener) || !function_exists($listener)) {
			return $listener;
		}
		return static function (mixed ...$args) use ($listener) {
			if (
				count($args) === 1 &&
				$args[0] instanceof EntityInterface &&
				(new \ReflectionFunction($listener))->getNumberOfParameters() > 1
			) {
				$args[] = $args[0]->getEntityTypeId();
			}
			return $listener(...$args);
		};
	}

	private function noOpinion(string $hook, mixed $result): AccessResultInterface
	{
		if ($result !== 'ignore') {
			CompatibilityRecord::note(
				'entity access hook',
				CompatibilityRecord::CHANGED,
				"a $hook result of type " . get_debug_type($result) . ' read as no opinion',
			);
		}
		return AccessResult::neutral();
	}

	/**
	 * Includes the `.module` file of every enabled module that has not been included yet.
	 *
	 * Core includes these in loadAll() at boot. A module delivered later in the same request is
	 * not included, and core resolves its hook functions by name, which then do not exist. Only
	 * the `.module` file is included here; `loadInclude()` guards against including it twice.
	 */
	private function includeModuleFiles(): void
	{
		if ($this->includingModuleFiles) {
			return;
		}
		$this->includingModuleFiles = true;
		try {
			foreach (array_keys($this->moduleList) as $module) {
				$this->loadInclude($module, 'module');
			}
		} finally {
			$this->includingModuleFiles = false;
		}
	}

	private function isLoadHookWithoutDrupalSeven(string $hook): bool
	{
		if (!str_ends_with($hook, '_load')) {
			return false;
		}
		$type = substr($hook, 0, -5);
		return !in_array($type, self::D7_LOAD_HOOKS, true) &&
			\Drupal::hasContainer() &&
			\Drupal::entityTypeManager()->hasDefinition($type);
	}

	/**
	 * Wraps a procedural access implementation that needs more arguments than the hook passes.
	 *
	 * Drupal 11 calls `MODULE_entity_access($entity, $operation, $account)` for every module. A
	 * Drupal 7 module can own a helper by that name with another signature (Search API's takes
	 * none and answers a boolean), which is called and read as no opinion. One that requires more
	 * arguments than the hook has would be an ArgumentCountError, so it is skipped and recorded.
	 */
	private function guardAccessListener(string $hook, mixed $listener): mixed
	{
		if (!is_string($listener) || !function_exists($listener)) {
			return $listener;
		}
		return static function (mixed ...$args) use ($hook, $listener) {
			if (
				(new \ReflectionFunction($listener))->getNumberOfRequiredParameters() > count($args)
			) {
				CompatibilityRecord::note(
					'entity access hook',
					CompatibilityRecord::REFUSED,
					"$listener skipped: it needs more arguments than $hook passes",
				);
				return null;
			}
			return $listener(...$args);
		};
	}

	/**
	 * Gives the Drupal 7 router path of a route, such as `admin/apps/%`.
	 *
	 * @param string $route_name
	 *   The route name.
	 */
	private static function rootPath(string $route_name): string
	{
		try {
			$path = \Drupal::service('router.route_provider')
				->getRouteByName($route_name)
				->getPath();
		} catch (\Throwable) {
			return '';
		}
		return ltrim((string) preg_replace('/\{[^}]+\}/', '%', $path), '/');
	}
}

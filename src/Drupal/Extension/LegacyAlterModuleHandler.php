<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleHandler;
use Drupal\Core\Hook\ImplementationList;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheSchema;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupflare\Anachron\Drupal\Asset\LegacyLibraryAlter;
use Drupflare\Anachron\Drupal\Field\LegacyFieldTypes;
use Drupal\views\ViewExecutable;
use Drupflare\Anachron\Drupal\LegacyGlobals;
use Drupflare\Anachron\Drupal\Menu\LegacyLocalTasksAlter;
use Drupflare\Anachron\Drupal\Queue\LegacyQueueWorker;
use Drupflare\Anachron\Drupal\Views\LegacyViewObject;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Php\PhaseTrace;

/**
 * The module handler, with the alters whose Drupal 7 and Drupal 11 arguments differ.
 *
 * Only `menu_local_tasks`, `system_info`, `library_info` and `queue_info` are routed away, and
 * `element_info` gets stubs for the Drupal 7 types Drupal 11 lacks; every other alter is core's. Entity load and access hooks of types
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
	 * Hooks Drupal 11 invokes that Drupal 7 never defined.
	 *
	 * A Drupal 7 module can own a function by that name for another reason (Features' own
	 * `features_rebuild()`), and Drupal 11 would call it as the hook.
	 */
	private const HOOKS_WITHOUT_DRUPAL_SEVEN = ['rebuild'];

	/**
	 * The views hooks whose first argument is the view, which Drupal 7 code reads as `$view->name`.
	 */
	private const VIEWS_HOOKS = [
		'views_pre_view',
		'views_pre_build',
		'views_post_build',
		'views_pre_execute',
		'views_post_execute',
		'views_pre_render',
		'views_post_render',
	];

	/**
	 * The hooks a cache flush runs, which a phase trace announces before they start.
	 */
	private const TRACED_HOOKS = [
		'cache_flush',
		'flush_caches',
		'rebuild',
		'menu',
		'menu_alter',
		'modules_installed',
		'modules_enabled',
		'theme',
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
	 * The Drupal 11 events that also run a Drupal 7 hook, by event.
	 *
	 * Drupal 11 uninstalls a module where Drupal 7 disabled it, so `modules_disabled` runs on
	 * uninstall.
	 */
	private const LEGACY_EVENTS = [
		'modules_uninstalled' => 'modules_disabled',
		'themes_installed' => 'themes_enabled',
		'themes_uninstalled' => 'themes_disabled',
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
	 * The hooks found in include files, by hook and function name, from the compiler pass.
	 *
	 * @var array<string, array<string, array{module: string, file: string}>>
	 */
	private array $includeHooks = [];

	/**
	 * The enabled modules' `hook_module_implements_alter()` functions, or null until looked up.
	 *
	 * @var string[]|null
	 */
	private ?array $implementsAlters = null;

	/**
	 * Sets the hooks found in the include files of the enabled modules.
	 *
	 * @param array<string, array<string, array{module: string, file: string}>> $hooks
	 *   The scan result of IncludeHooks.
	 */
	public function setIncludeHooks(array $hooks): void
	{
		$this->includeHooks = $hooks;
	}

	/**
	 * Adds the Drupal 11 cache columns to a Drupal 7 cache table in `hook_schema()`.
	 *
	 * drupal_get_schema() and drupal_get_module_schema() both read the schema through here.
	 */
	public function invoke($module, $hook, array $args = [])
	{
		$result = parent::invoke($module, $hook, $args);
		if ($hook !== 'schema' || !is_array($result)) {
			return $result;
		}
		return LegacyCacheSchema::withBackendColumns($result);
	}

	/**
	 * Includes the files of a hook's include-file implementations and adds them to core's list.
	 *
	 * Drupal 11.4 finds these itself and Drupal 12 does not, so an implementation core already
	 * lists is left where core put it. A new one goes after the last entry of a module that is not
	 * later in the module list, which keeps core's own order for everything else.
	 *
	 * @param string $hook
	 *   The hook name.
	 */
	private function addIncludeHooks(string $hook): void
	{
		$order = array_flip(array_keys($this->moduleList));
		foreach ($this->includeHooks[$hook] ?? [] as $function => $found) {
			$module = $found['module'];
			if (!isset($order[$module])) {
				continue;
			}
			include_once $this->root . '/' . $found['file'];
			if (!function_exists($function) || isset($this->hookLists[$hook][$function])) {
				continue;
			}
			$list = $this->hookLists[$hook] ?? [];
			$position = 0;
			$count = 0;
			foreach ($list as $listed) {
				$count++;
				if (($order[$listed] ?? PHP_INT_MAX) <= $order[$module]) {
					$position = $count;
				}
			}
			$this->hookLists[$hook] =
				array_slice($list, 0, $position, true) + [$function => $module] +
				array_slice($list, $position, null, true);
		}
	}

	/**
	 * Clears the implementation cache, including the alias lists.
	 */
	public function resetImplementations()
	{
		$this->aliasLists = [];
		$this->implementsAlters = null;
		parent::resetImplementations();
	}

	/**
	 * Brings core's list for a hook to what Drupal 7 would have listed.
	 *
	 * @param string $hook
	 *   The hook name.
	 */
	private function prepareHookList(string $hook): void
	{
		// loads the hook data, which core reads lazily, without building a list for a real hook
		parent::getHookImplementationList('anachron_hook_data_load');
		$this->addIncludeHooks($hook);
		$this->dropMethodsNamedLikeHooks($hook);
		$this->applyImplementsAlters($hook);
		if ($hook === 'requirements') {
			$this->defineRequirementConstants();
		}
	}

	/**
	 * Defines the REQUIREMENT_* constants that Drupal 12 dropped, before a hook_requirements() runs.
	 *
	 * Drupal 11 declares them in install.inc, so that file is loaded first and a plain define()
	 * earlier in the request would collide with it. Drupal 7 install files return these values.
	 */
	private function defineRequirementConstants(): void
	{
		if (defined('REQUIREMENT_ERROR')) {
			return;
		}
		$install = $this->root . '/core/includes/install.inc';
		if (is_file($install)) {
			require_once $install;
		}
		foreach (
			[
				'REQUIREMENT_INFO' => -1,
				'REQUIREMENT_OK' => 0,
				'REQUIREMENT_WARNING' => 1,
				'REQUIREMENT_ERROR' => 2,
			]
			as $name => $value
		) {
			defined($name) || define($name, $value);
		}
	}

	/**
	 * Runs the Drupal 7 `hook_module_implements_alter()` functions over a hook's modules.
	 *
	 * Drupal 11 runs them while it compiles the container and Drupal 12 does not run them at all,
	 * so they run here on both; one that reorders or removes a module gives the same result twice.
	 * Each function gets the modules as keys with a false group, as Drupal 7 did, and the list is
	 * rebuilt in the order and with the modules it leaves.
	 *
	 * @param string $hook
	 *   The hook name.
	 */
	private function applyImplementsAlters(string $hook): void
	{
		if ($hook === 'module_implements_alter' || empty($this->hookLists[$hook])) {
			return;
		}
		$this->implementsAlters ??= array_values(
			array_filter(
				array_map(
					static fn(string $module): string => $module . '_module_implements_alter',
					array_keys($this->moduleList),
				),
				'function_exists',
			),
		);
		if ($this->implementsAlters === []) {
			return;
		}
		$byModule = [];
		foreach ($this->hookLists[$hook] as $identifier => $module) {
			$byModule[$module][$identifier] = $module;
		}
		$implementations = array_fill_keys(array_keys($byModule), false);
		foreach ($this->implementsAlters as $alter) {
			$alter($implementations, $hook);
		}
		$ordered = [];
		foreach (array_keys($implementations) as $module) {
			$ordered += $byModule[$module] ?? [];
		}
		$this->hookLists[$hook] = $ordered;
	}

	/**
	 * Removes the procedural implementations of a hook that are not functions.
	 *
	 * Core scans the files of a module for functions named MODULE_HOOK, and its parser also reads
	 * the methods of a class as functions. A Drupal 7 class with a method such as config_menu()
	 * beside an enabled module named config is then listed as an implementation of hook_menu, and
	 * resolving it throws for every implementation of that hook. The entry is dropped and recorded.
	 *
	 * @param string $hook
	 *   The hook name.
	 */
	private function dropMethodsNamedLikeHooks(string $hook): void
	{
		foreach ($this->hookLists[$hook] ?? [] as $identifier => $module) {
			$identifier = (string) $identifier;
			if (str_contains($identifier, ':') || function_exists($identifier)) {
				continue;
			}
			unset($this->hookLists[$hook][$identifier]);
			CompatibilityRecord::note(
				"hook_$hook",
				CompatibilityRecord::REFUSED,
				"$identifier is not a function; a class method named like a hook is skipped",
			);
		}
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
			$this->prepareHookList($hook);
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
	 * Lists the modules that implement a hook, as Drupal 8 to 10 did.
	 *
	 * @param string $hook
	 *   The hook name.
	 *
	 * @return string[]
	 *   The module names, in hook order.
	 */
	public function getImplementations($hook)
	{
		return array_values(array_unique($this->getHookImplementationList($hook)->modules));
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
		if (is_array($type) && in_array('form_system_modules', $type, true) && is_array($data)) {
			self::defaultModuleLinks($data);
		}
		if ($type === 'library_info' && is_array($data) && $this->isEnabledModule($context1)) {
			$module = (string) $context1;
			LegacyLibraryAlter::run(
				$data,
				$module,
				$this->getModule($module)->getPath(),
				fn(array &$legacy) => $this->alter('library', $legacy, $module),
			);
		}
		if ($type === 'queue_info' && is_array($data)) {
			$owners = [];
			$queues = [];
			$this->invokeAllWith('cron_queue_info', static function (
				callable $listener,
				string $module,
			) use (&$queues, &$owners): void {
				foreach ((array) $listener() as $name => $queue) {
					$queues[$name] = $queue;
					$owners[$name] = $module;
				}
			});
			$this->alter('cron_queue_info', $queues);
			LegacyQueueWorker::addDefinitions($data, $queues, $owners);
		}
		parent::alter($type, $data, $context1, $context2);
	}

	private function isEnabledModule(mixed $module): bool
	{
		return is_string($module) && $this->moduleExists($module);
	}

	/**
	 * Gives every row of the modules list the `links` Drupal 7 always set.
	 *
	 * Drupal 11 leaves the key out of a module with no help, permissions or configure link, and a
	 * Drupal 7 alter reads `$row['links']` without checking it.
	 *
	 * @param array<mixed> $form
	 *   The `system_modules` form.
	 */
	private static function defaultModuleLinks(array &$form): void
	{
		foreach ($form['modules'] ?? [] as $package => $rows) {
			if (!is_array($rows) || str_starts_with((string) $package, '#')) {
				continue;
			}
			foreach ($rows as $name => $row) {
				if (is_array($row) && !str_starts_with((string) $name, '#')) {
					$form['modules'][$package][$name]['links'] ??= [];
				}
			}
		}
	}

	/**
	 * Lists the listeners of an alter, giving Drupal 7 block alters a block object.
	 *
	 * Drupal 11 passes `hook_block_view_alter()` the block plugin, and a Drupal 7 implementation
	 * reads `$block->module` and `$block->delta` from it.
	 *
	 * @param list<string> $hooks
	 *   The alter hooks that were asked for.
	 *
	 * @return list<callable>
	 *   The implementations.
	 */
	protected function getCombinedListeners(array $hooks): array
	{
		$listeners = parent::getCombinedListeners($hooks);
		if (!str_starts_with($hooks[0] ?? '', 'block_view')) {
			return $listeners;
		}
		return array_map(function (callable $listener) use ($hooks): callable {
			if (!is_string($listener) || !$this->isDrupalSevenFunction($listener, $hooks)) {
				return $listener;
			}
			return static function (&$data, $plugin = null, &$context = null) use ($listener) {
				$listener(
					$data,
					$plugin instanceof BlockPluginInterface
						? LegacyBlockObject::fromPlugin($plugin)
						: $plugin,
					$context,
				);
			};
		}, $listeners);
	}

	/**
	 * Tells whether a procedural hook implementation belongs to a Drupal 7 module.
	 *
	 * @param string $function
	 *   The function name, `MODULE_HOOK`.
	 * @param list<string> $hooks
	 *   The hooks the function may implement.
	 */
	private function isDrupalSevenFunction(string $function, array $hooks): bool
	{
		foreach ($hooks as $hook) {
			$suffix = '_' . $hook;
			if (str_ends_with($function, $suffix)) {
				$module = substr($function, 0, -strlen($suffix));
				return $this->moduleExists($module) && $this->isDrupalSevenModule($module);
			}
		}
		return false;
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
		HookDepthGuard::mark('theme-init-and-user-load');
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
				$callback(self::withEntityType($listener, true), $module);
			}
			return;
		}
		if ($this->isEntityLifecycleHook($hook)) {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				$callback(self::withEntityType($listener, false), $module);
			}
			return;
		}
		if (in_array($hook, self::HOOKS_WITHOUT_DRUPAL_SEVEN, true)) {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				if (is_string($listener) && $this->isDrupalSevenModule($module)) {
					CompatibilityRecord::note(
						'hook without Drupal 7 counterpart',
						CompatibilityRecord::REFUSED,
						"$listener skipped: Drupal 7 had no $hook hook",
					);
					continue;
				}
				$callback(self::recordingFailure($hook, $listener), $module);
			}
			return;
		}
		if (in_array($hook, self::VIEWS_HOOKS, true)) {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				$callback(self::withViewObject($listener), $module);
			}
			return;
		}
		if ($hook === 'user_login') {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				$callback(self::withLoginArguments($listener), $module);
			}
			return;
		}
		if ($hook === 'help') {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				$callback(self::withHelpArguments($listener), $module);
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
		LegacyGlobals::ensure();
		$results = PhaseTrace::enabled()
			? PhaseTrace::around(
				"hook $hook",
				fn() => parent::invokeAll($hook, self::asReferences($args)),
				in_array($hook, self::TRACED_HOOKS, true),
			)
			: parent::invokeAll($hook, self::asReferences($args));
		if (isset(self::LEGACY_EVENTS[$hook])) {
			$this->invokeAll(self::LEGACY_EVENTS[$hook], [$args[0] ?? []]);
		}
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
	 * Makes every argument a reference, so a Drupal 7 `hook_views_pre_view(&$view)` is not refused.
	 *
	 * Core copies the argument list and calls the implementation with values, and PHP 8 warns when a
	 * by-reference parameter gets one. A reference slot survives the copy.
	 *
	 * @param array<int, mixed> $args
	 *
	 * @return array<int, mixed>
	 */
	private static function asReferences(array $args): array
	{
		$references = [];
		foreach ($args as $key => &$value) {
			$references[$key] = &$value;
		}
		return $references;
	}

	/**
	 * Fits an implementation of a generic entity hook to the arguments a caller passes.
	 *
	 * Drupal 11 passes the entity alone, and a Drupal 7 implementation with two parameters
	 * (`hook_entity_presave($entity, $type)`) gets the entity type ID as the second. A legacy entity
	 * object, such as a Search API index, is no Drupal 11 entity, and an implementation typed for
	 * one is skipped and recorded: Drupal 7 had no such implementation.
	 */
	private static function withEntityType(callable $listener, bool $generic): callable
	{
		return static function (mixed ...$args) use ($listener, $generic) {
			$function = new \ReflectionFunction(\Closure::fromCallable($listener));
			$first = $function->getParameters()[0]?->getType();
			if (
				isset($args[0]) &&
				!($args[0] instanceof EntityInterface) &&
				$first instanceof \ReflectionNamedType &&
				!$first->isBuiltin() &&
				is_a($first->getName(), EntityInterface::class, true)
			) {
				CompatibilityRecord::note(
					'entity hook',
					CompatibilityRecord::REFUSED,
					$function->getName() .
						' skipped: it takes a Drupal 11 entity and got ' .
						get_debug_type($args[0]),
				);
				return null;
			}
			if (
				$generic &&
				count($args) === 1 &&
				$args[0] instanceof EntityInterface &&
				$function->getNumberOfParameters() > 1
			) {
				$args[] = $args[0]->getEntityTypeId();
			}
			// an untyped first parameter is a Drupal 7 implementation, which reads Drupal 7 properties
			if (
				is_string($listener) &&
				$first === null &&
				($args[0] ?? null) instanceof ContentEntityInterface &&
				$function->getParameters() !== []
			) {
				$view = new LegacyEntity($args[0]);
				$args[0] = $view;
				try {
					return $listener(...$args);
				} finally {
					$view->commit();
				}
			}
			return $listener(...$args);
		};
	}

	/**
	 * Gives a procedural `hook_user_login(&$edit, $account)` the form values Drupal 7 passed first.
	 *
	 * Drupal 11 passes the account alone, so a two-parameter implementation is an ArgumentCountError.
	 */
	private static function withLoginArguments(callable $listener): callable
	{
		return static function (mixed ...$args) use ($listener) {
			if (
				!is_string($listener) ||
				(new \ReflectionFunction($listener))->getNumberOfRequiredParameters() < 2
			) {
				return $listener(...$args);
			}
			$edit = [];
			return $listener($edit, $args[0]);
		};
	}

	/**
	 * Hands a procedural Drupal 7 views hook the view as Drupal 7 shaped it.
	 *
	 * Only a function with no type on its first parameter gets the object, so an implementation
	 * written for Drupal 11 keeps the executable. The other arguments stay references to the
	 * caller's variables, so `&$args` and `&$output` still write through.
	 */
	private static function withViewObject(callable $listener): callable
	{
		return static function (mixed &...$args) use ($listener) {
			if (
				!is_string($listener) ||
				!(($args[0] ?? null) instanceof ViewExecutable) ||
				(new \ReflectionFunction($listener))->getParameters()[0]?->getType() !== null
			) {
				return $listener(...$args);
			}
			// the first slot is a value, so a later listener still gets the executable
			$call = [new LegacyViewObject($args[0])];
			foreach ($args as $index => &$argument) {
				if ($index > 0) {
					$call[$index] = &$argument;
				}
			}
			unset($argument);
			return $listener(...$call);
		};
	}

	/**
	 * Gives a procedural `hook_help($path, $arg)` the Drupal 7 arguments.
	 *
	 * Drupal 11 passes a route name and a route match. A Drupal 7 implementation reads the router
	 * path (`admin/help#module` for a module's help page) and the list of path parts, and one typed
	 * `array $arg` is a TypeError with the route match.
	 */
	private static function withHelpArguments(callable $listener): callable
	{
		return static function (mixed ...$args) use ($listener) {
			$second =
				(new \ReflectionFunction(\Closure::fromCallable($listener)))->getParameters()[1] ??
				null;
			$type = $second?->getType();
			$route_name = $args[0] ?? '';
			if (
				!is_string($listener) ||
				!is_string($route_name) ||
				($type instanceof \ReflectionNamedType &&
					is_a($type->getName(), RouteMatchInterface::class, true))
			) {
				return $listener(...$args);
			}
			$path = str_starts_with($route_name, 'help.page.')
				? 'admin/help#' . substr($route_name, strlen('help.page.'))
				: self::rootPath($route_name);
			$arg = explode('/', trim(\Drupal::service('path.current')->getPath(), '/'));
			return $listener($path, $arg);
		};
	}

	/**
	 * Tells a Drupal 7 module from one written for a later core.
	 *
	 * A module that ships its `.info` file is Drupal 7. One delivered as a converted `.info.yml` has
	 * no `.info` beside it, and the converter drops `core` and writes no `core_version_requirement`,
	 * which the info parser records as `(none)`. A Drupal 8 module that says `core: 8.x` has both.
	 */
	private function isDrupalSevenModule(string $module): bool
	{
		$path = $this->root . '/' . $this->getModule($module)->getPath();
		if (is_file("$path/$module.info")) {
			return true;
		}
		if (!Drupal::hasContainer()) {
			return false;
		}
		$info = Drupal::service('extension.list.module')->getAllAvailableInfo()[$module] ?? [];
		return ($info['anachron_core_requirement'] ?? null) === '(none)' && !isset($info['core']);
	}

	/**
	 * Keeps a procedural implementation that throws from stopping a hook Drupal 7 never had.
	 *
	 * The function may only share the hook's name, so what it raises is not the site's failure.
	 */
	private static function recordingFailure(string $hook, callable $listener): callable
	{
		if (!is_string($listener)) {
			return $listener;
		}
		return static function (mixed ...$args) use ($hook, $listener) {
			try {
				return $listener(...$args);
			} catch (\Throwable $error) {
				CompatibilityRecord::note(
					'hook without Drupal 7 counterpart',
					CompatibilityRecord::REFUSED,
					"$listener raised " .
						get_class($error) .
						' as the ' .
						$hook .
						' hook: ' .
						$error->getMessage(),
				);
				return null;
			}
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

	/**
	 * Tells `hook_node_presave()` and its kin from other hooks.
	 *
	 * Drupal 7's user hooks of this kind take `$edit` first, so they are left as they were.
	 */
	private function isEntityLifecycleHook(string $hook): bool
	{
		if (!preg_match('/^(.+)_(presave|insert|update|predelete|delete)$/', $hook, $match)) {
			return false;
		}
		if ($match[1] === 'user' && $match[2] !== 'delete' && $match[2] !== 'predelete') {
			return false;
		}
		return \Drupal::hasContainer() && \Drupal::entityTypeManager()->hasDefinition($match[1]);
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

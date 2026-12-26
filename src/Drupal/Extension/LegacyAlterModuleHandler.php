<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal;
use Drupal\image\Entity\ImageStyle;
use Drupal\system\Entity\Menu;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Database\Query\SelectExtender;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleHandler;
use Drupal\Core\Hook\ImplementationList;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheSchema;
use Drupflare\Anachron\Drupal\Database\LegacyPrimaryKey;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupflare\Anachron\Drupal\Entity\LegacyEntityTypes;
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
		'views_query_substitutions',
		'views_analyze',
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
	 * The entity view hooks Drupal 7 called as `hook_node_view($node, $view_mode, $langcode)`.
	 */
	private const ENTITY_VIEW_HOOKS = [
		'node_view',
		'user_view',
		'comment_view',
		'taxonomy_term_view',
	];

	/**
	 * The Drupal 7 user save hooks, which take `&$edit, $account, $category` where Drupal 11 passes the entity.
	 */
	private const USER_SAVE_HOOKS = ['user_presave', 'user_insert', 'user_update'];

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
	 * The bins drupal_flush_all_caches() cleared in Drupal 7, besides those flush_caches() named.
	 */
	private const DRUPAL_SEVEN_BINS = [
		'cache',
		'cache_path',
		'cache_filter',
		'cache_bootstrap',
		'cache_page',
	];

	/**
	 * Implementation lists with the kept Drupal 7 functions of aliased modules added, by hook.
	 *
	 * @var array<string, ImplementationList>
	 */
	private array $aliasLists = [];

	/**
	 * The Drupal 7 modules that share their directory, or null until listed.
	 *
	 * @var list<string>|null
	 */
	private ?array $sharing = null;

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
	 * Adds the Drupal 11 cache columns to a Drupal 7 cache table in `hook_schema()`, and settles a
	 * hook that both core and a Drupal 7 file implement for one module.
	 *
	 * drupal_get_schema() and drupal_get_module_schema() both read the schema through here.
	 */
	public function invoke($module, $hook, array $args = [])
	{
		$listeners = $this->getHookImplementationList($hook)->getForModule($module);
		// views ships hooks on behalf of core modules; drupal 11 passes them objects, drupal 7 arrays
		if (count($listeners) === 2 && count(array_filter($listeners, is_string(...))) === 1) {
			$wantsCore = array_filter($args, is_object(...)) !== [];
			$chosen = array_filter($listeners, static fn($l) => is_string($l) !== $wantsCore);
			return reset($chosen)(...$args);
		}
		$view =
			$hook === 'preprocess_views_view' && is_array($args[0] ?? null)
				? $args[0]['view'] ?? null
				: null;
		if (
			is_object($view) &&
			!($view instanceof ViewExecutable) &&
			!$this->isDrupalSevenModule($module)
		) {
			CompatibilityRecord::note(
				'views hook',
				CompatibilityRecord::REFUSED,
				"$module preprocess_views_view skipped for a Drupal 7 view: core calls getTitle() on it",
			);
			return null;
		}
		try {
			$result = parent::invoke($module, $hook, $args);
		} catch (\Throwable $error) {
			if (!isset($this->moduleList[$module]) || !$this->isDrupalSevenModule($module)) {
				throw $error;
			}
			DrupalSevenFailure::record("$module $hook", $error);
			return self::failClosed($hook, $args);
		}
		if ($hook !== 'schema' || !is_array($result)) {
			return $result;
		}
		return LegacyCacheSchema::withBackendColumns(LegacyPrimaryKey::forSqlite($result));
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
			$path = $this->root . '/' . $found['file'];
			$this->dropCoreIncludesDeclaring($hook, $function, $path);
			include_once $path;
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
	 * Stops core from including another file of this hook that declares the function kept here.
	 *
	 * Core keeps one include file per function, so a root `MODULE.views.inc` and a
	 * `views/MODULE.views.inc` that both declare a function would both load: this scan includes
	 * the one it indexed and core includes the one it found.
	 *
	 * @param string $hook
	 *   The hook name.
	 * @param string $function
	 *   The function kept.
	 * @param string $keep
	 *   The file that declares it.
	 */
	private function dropCoreIncludesDeclaring(string $hook, string $function, string $keep): void
	{
		if (!isset($this->hookIncludes[$hook])) {
			return;
		}
		$keep = realpath($keep);
		$this->hookIncludes[$hook] = array_values(
			array_filter(
				$this->hookIncludes[$hook],
				static fn(string $include): bool => realpath($include) === $keep ||
					!in_array(
						$function,
						IncludeHooks::functions((string) file_get_contents($include)),
						true,
					),
			),
		);
	}

	/**
	 * Clears the implementation cache, including the alias lists.
	 */
	public function resetImplementations()
	{
		$this->aliasLists = [];
		$this->sharing = null;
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
		if (!isset($this->hookIncludes[$hook])) {
			return;
		}
		// a file core would include for a method only declares a class, often of a module that is off
		$this->hookIncludes[$hook] = array_values(
			array_filter(
				$this->hookIncludes[$hook],
				static fn(string $include): bool => preg_grep(
					'/_' . preg_quote($hook, '/') . '$/',
					IncludeHooks::functions((string) file_get_contents($include)),
				) !== [],
			),
		);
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
			$function = ModuleAliases::aliasedImplementation(
				$legacy,
				$module,
				$hook,
				$this->root . '/' . $this->getModule($module)->getPath(),
			);
			if ($function !== null) {
				$listeners[] = $function;
				$modules[] = $module;
			}
		}
		// drupal 11 gives a directory's files to one module, so a sibling's hooks go unlisted
		foreach ($this->modulesSharingADirectory() as $module) {
			$function = "{$module}_$hook";
			if (!in_array($module, $modules, true) && function_exists($function)) {
				$listeners[] = $function;
				$modules[] = $module;
			}
		}
		return $this->aliasLists[$hook] = new ImplementationList($listeners, $modules);
	}

	/**
	 * The enabled Drupal 7 modules that share their directory with another extension.
	 *
	 * @return list<string>
	 *   The module names.
	 */
	private function modulesSharingADirectory(): array
	{
		if ($this->sharing === null) {
			$directories = [];
			foreach ($this->moduleList as $name => $extension) {
				$directories[$extension->getPath()][] = (string) $name;
			}
			$this->sharing = [];
			foreach ($directories as $names) {
				if (count($names) > 1) {
					array_push(
						$this->sharing,
						...array_values(array_filter($names, $this->isDrupalSevenModule(...))),
					);
				}
			}
		}
		return $this->sharing;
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
			// drupal 11 never calls hook_element_info(), so a drupal 7 type would have no defaults
			$this->invokeAllWith('element_info', function (callable $hook) use (&$data): void {
				$data += (array) $hook();
			});
			$stubbed = LegacyElementInfoTypes::stub($data);
			try {
				parent::alter($type, $data, $context1, $context2);
			} finally {
				LegacyElementInfoTypes::drop($data, $stubbed);
			}
			if (isset($data['processed_text'])) {
				$data['processed_text']['#pre_render'] = [
					[LegacyElementRenderer::class, 'preRenderCheckMarkup'],
					...$data['processed_text']['#pre_render'] ?? [],
				];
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
		if ($type === 'field_info' && is_array($data)) {
			$stubbed = self::stubFieldSettings($data);
			try {
				parent::alter($type, $data, $context1, $context2);
			} finally {
				foreach ($stubbed as $id => $keys) {
					foreach ($keys as $key) {
						unset($data[$id][$key]);
					}
				}
			}
			return;
		}
		if ($type === 'entity_bundle_info' && is_array($data)) {
			self::declaredBundles($data);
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
	 * Gives each declared type with field tables the bundles `entity_get_info()` lists for it.
	 *
	 * @param array<mixed> $bundles
	 */
	private static function declaredBundles(array &$bundles): void
	{
		foreach (\Drupal::entityTypeManager()->getDefinitions() as $id => $definition) {
			if ($definition->get(LegacyEntityTypes::MARK) !== true) {
				continue;
			}
			$listed = (array) (entity_get_info($id)['bundles'] ?? []);
			if ($listed !== []) {
				$bundles[$id] = array_map(
					static fn(array $info): array => ['label' => $info['label'] ?? $id],
					$listed,
				);
			}
		}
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
		if (in_array('query_views_alter', $hooks, true)) {
			// drupal 7 views' query alter empties the conditions of a core view's query
			return array_map(
				static fn(callable $listener): callable => is_string($listener) &&
				str_ends_with($listener, 'anachron_views_query_views_alter')
					? static function (&$query) use ($listener): void {
						if (!($query->getMetaData('view') instanceof ViewExecutable)) {
							$listener($query);
						}
					}
					: $listener,
				$listeners,
			);
		}
		if (in_array('entity_view_alter', $hooks, true)) {
			$entityListeners = $this->getHookImplementationList('entity_view_alter')->listeners;
			$listeners = array_map(
				static fn(callable $listener): callable => in_array(
					$listener,
					$entityListeners,
					true,
				)
					? self::withEntityTypeName($listener)
					: $listener,
				$listeners,
			);
		}
		if (in_array('entity_query_alter', $hooks, true)) {
			// drupal 7 alters an EntityFieldQuery; drupal 11 passes its own content or config query
			return array_map(function (callable $listener) use ($hooks): callable {
				if (!is_string($listener) || !$this->isDrupalSevenFunction($listener, $hooks)) {
					return $listener;
				}
				return static function (
					&$data,
					&$context1 = null,
					&$context2 = null,
				) use ($listener) {
					// drupal 11 has no such class unless something ports it
					if (is_a($data, 'EntityFieldQuery')) {
						$listener($data, $context1, $context2);
					}
				};
			}, $listeners);
		}
		if (!str_starts_with($hooks[0] ?? '', 'block_view')) {
			// only where core passes an entity; alterDeprecated() cannot read a wrapped listener
			if (!in_array('node_access_records_alter', $hooks, true)) {
				return $listeners;
			}
			return array_map(
				fn(callable $listener): callable => is_string($listener) &&
				$this->isDrupalSevenFunction($listener, $hooks)
					? self::withEntityContext($listener)
					: $listener,
				$listeners,
			);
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
	 * Hands a procedural Drupal 7 alter its context entity as Drupal 7 shaped it.
	 *
	 * `hook_node_access_records_alter(&$grants, $node)` reads `$node->nid`, which on a Drupal 11
	 * entity is a field item list.
	 */
	private static function withEntityContext(string $listener): callable
	{
		return static function (
			mixed &$data,
			mixed &$context1 = null,
			mixed &$context2 = null,
		) use ($listener): void {
			$parameters = (new \ReflectionFunction($listener))->getParameters();
			$call = [&$data];
			$views = [];
			foreach ([1 => &$context1, 2 => &$context2] as $index => &$context) {
				if (
					$context instanceof ContentEntityInterface &&
					isset($parameters[$index]) &&
					$parameters[$index]->getType() === null
				) {
					$views[$index] = new LegacyEntity($context);
					$call[$index] = &$views[$index];
				} else {
					$call[$index] = &$context;
				}
			}
			$listener(...$call);
			foreach ($views as $view) {
				$view->commit();
			}
		};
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
	 * Gives each field type the `settings` and `instance_settings` arrays that a Drupal 7
	 * field_info alter adds to.
	 *
	 * Drupal 7 declared them in hook_field_info(); core's definitions do not, so `+=` on the
	 * missing key is a TypeError. The stubs are dropped after the alter, so additions do not
	 * reach the field types.
	 *
	 * @param array<string, mixed> $definitions
	 *   The field type definitions, keyed by plugin ID.
	 * @return array<string, string[]>
	 *   The keys that were given to each ID.
	 */
	private static function stubFieldSettings(array &$definitions): array
	{
		$stubbed = [];
		foreach ($definitions as $id => &$definition) {
			if (!is_array($definition)) {
				continue;
			}
			foreach (['settings', 'instance_settings'] as $key) {
				if (!array_key_exists($key, $definition)) {
					$definition[$key] = [];
					$stubbed[$id][] = $key;
				}
			}
		}
		unset($definition);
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
		$callback = $this->guardDrupalSeven($hook, $callback);
		if (str_ends_with($hook, '_access')) {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				$callback($this->guardAccessListener($hook, $listener), $module);
			}
			return;
		}
		if ($hook === 'entity_view' || in_array($hook, self::ENTITY_VIEW_HOOKS, true)) {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				$callback(
					self::withEntityViewArguments($listener, $hook === 'entity_view'),
					$module,
				);
			}
			return;
		}
		if (in_array($hook, ['menu_insert', 'menu_update', 'menu_delete'], true)) {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				$callback(self::withMenuArray($listener), $module);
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
		if ($hook === 'image_style_flush') {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				$callback(self::withStyleArray($listener), $module);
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
		if (in_array($hook, self::USER_SAVE_HOOKS, true)) {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				$callback(
					self::withUserSaveArguments($listener, $hook === 'user_presave'),
					$module,
				);
			}
			return;
		}
		if ($hook === 'tokens') {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				$callback(self::withTokenData($listener), $module);
			}
			return;
		}
		if ($hook === 'node_load') {
			foreach (
				$this->getHookImplementationList($hook)->iterateByModule()
				as $module => $listener
			) {
				$callback(self::withNodeLoadArguments($listener), $module);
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
		if ($hook === 'modules_installed') {
			$this->enableDrupalSeven((array) ($args[0] ?? []));
		}
		if ($hook === 'entity_bundle_create') {
			anachron_create_pending_field_instances((string) $args[0], (string) $args[1]);
		}
		if ($hook === 'cache_flush') {
			$this->clearDrupalSevenBins();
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
	 * Runs `hook_enable()` of each Drupal 7 module just installed, then `hook_modules_enabled()`,
	 * as Drupal 7's module_enable() did after the install hooks.
	 *
	 * @param string[] $modules
	 */
	private function enableDrupalSeven(array $modules): void
	{
		// drupal 7 had every enabled module loaded, and an enable hook calls its dependencies
		foreach (array_keys($this->moduleList) as $module) {
			if ($this->isDrupalSevenModule($module)) {
				$this->load($module);
			}
		}
		foreach ($modules as $module) {
			if (!isset($this->moduleList[$module]) || !$this->isDrupalSevenModule($module)) {
				continue;
			}
			$this->loadInclude($module, 'install');
			$function = $module . '_enable';
			if (function_exists($function)) {
				DrupalSevenFailure::run("$module enable", $function, [], null);
			}
		}
		$this->invokeAll('modules_enabled', [$modules]);
	}

	/**
	 * Clears the bins Drupal 7's drupal_flush_all_caches() cleared, and those each flush_caches() named.
	 *
	 * Drupal 11 clears only the bins that have a service, so a Drupal 7 table would keep its items.
	 */
	private function clearDrupalSevenBins(): void
	{
		$bins = array_merge(module_invoke_all('flush_caches'), self::DRUPAL_SEVEN_BINS);
		foreach (array_unique(array_map('strval', $bins)) as $bin) {
			cache_clear_all('*', $bin, true);
		}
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
	 * Gives a Drupal 7 `hook_tokens()` its data as Drupal 7 shaped it.
	 *
	 * Token code reads ids and bundles off the data, which on a Drupal 11 entity are field item
	 * lists. A Drupal 11 implementation takes a fifth argument and keeps the entity.
	 */
	private static function withTokenData(callable $listener): callable
	{
		return static function (mixed ...$args) use ($listener) {
			if (
				is_string($listener) &&
				is_array($args[2] ?? null) &&
				(new \ReflectionFunction($listener))->getNumberOfParameters() < 5
			) {
				$args[2] = array_map(LegacyEntity::wrap(...), $args[2]);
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
	 * Gives a procedural Drupal 7 `hook_user_presave()`, `_insert()` or `_update()` its arguments.
	 *
	 * Drupal 11 passes the entity alone. The edit array starts empty, since Drupal 11 keeps no
	 * submitted form values. On presave, a key the hook set becomes a field of the entity when the
	 * entity has that field. The account is a Drupal 7 view of the entity, and the category is the
	 * one `user_save()` defaults to.
	 */
	private static function withUserSaveArguments(callable $listener, bool $presave): callable
	{
		return static function (mixed ...$args) use ($listener, $presave) {
			if (!self::takesDrupalSevenArguments($listener, 2)) {
				return $listener(...$args);
			}
			$entity = $args[0];
			$account =
				$entity instanceof ContentEntityInterface ? new LegacyEntity($entity) : $entity;
			$edit = [];
			$listener($edit, $account, 'account');
			if ($account instanceof LegacyEntity) {
				$account->commit();
			}
			if ($presave && $entity instanceof FieldableEntityInterface) {
				self::setFields($entity, $edit);
			}
			return null;
		};
	}

	/**
	 * Sets each key of a Drupal 7 edit array that names a field of the entity.
	 *
	 * @param array<string, mixed> $edit
	 */
	private static function setFields(FieldableEntityInterface $entity, array $edit): void
	{
		foreach ($edit as $field => $value) {
			if ($entity->hasField($field)) {
				$entity->set($field, $value);
			}
		}
	}

	/**
	 * Gives a procedural Drupal 7 entity view hook the entity and view mode it was called with.
	 *
	 * Drupal 11 passes the render array, the entity, the display and the view mode. Drupal 7 passed
	 * the entity as a Drupal 7 view, then the view mode and the language, and the hook added to
	 * `$entity->content`. The content is copied back into the render array after the call.
	 */
	private static function withEntityViewArguments(callable $listener, bool $generic): callable
	{
		return static function (mixed &...$args) use ($listener, $generic) {
			if (!self::takesDrupalSevenViewArguments($listener, $args)) {
				// drupal 11 passes a render array first; a drupal 7 entity there is not for it
				if (!is_string($listener) && !is_array($args[0] ?? null)) {
					return null;
				}
				return $listener(...$args);
			}
			$entity = $args[1];
			$view = new LegacyEntity($entity);
			$view->content = $args[0];
			$langcode = $entity->language()->getId();
			$call = $generic
				? [$view, $entity->getEntityTypeId(), $args[3], $langcode]
				: [$view, $args[3], $langcode];
			try {
				$listener(...$call);
			} finally {
				$view->commit();
			}
			$args[0] = $view->content;
			return null;
		};
	}

	/**
	 * Tells whether a procedural entity view hook is a Drupal 7 implementation.
	 *
	 * Drupal 7 takes the build by value, and a Drupal 11 implementation takes it by reference.
	 *
	 * @param array<int, mixed> $args
	 */
	private static function takesDrupalSevenViewArguments(mixed $listener, array $args): bool
	{
		if (!is_string($listener) || !(($args[1] ?? null) instanceof ContentEntityInterface)) {
			return false;
		}
		$first = (new \ReflectionFunction($listener))->getParameters()[0] ?? null;
		return $first !== null && $first->getType() === null && !$first->isPassedByReference();
	}

	/**
	 * Gives a Drupal 7 `hook_entity_view_alter(&$build, $type)` the entity type name Drupal 7 passed.
	 *
	 * Drupal 11 passes the entity in that place, so an untyped second parameter gets its entity type.
	 */
	private static function withEntityTypeName(callable $listener): callable
	{
		if (!is_string($listener)) {
			return $listener;
		}
		$second = (new \ReflectionFunction($listener))->getParameters()[1] ?? null;
		if ($second === null || $second->getType() !== null) {
			return $listener;
		}
		return static function (&$data, $context1 = null, $context2 = null) use ($listener) {
			return $listener(
				$data,
				$context1 instanceof EntityInterface ? $context1->getEntityTypeId() : $context1,
				$context2,
			);
		};
	}

	/**
	 * Gives a procedural Drupal 7 `hook_node_load($nodes, $types)` the node types Drupal 7 listed.
	 *
	 * Drupal 11 passes the nodes alone. The types are the distinct bundles, in load order, as Drupal 7's
	 * node controller passed them.
	 */
	private static function withNodeLoadArguments(callable $listener): callable
	{
		return static function (mixed ...$args) use ($listener) {
			if (!self::takesDrupalSevenArguments($listener, 2)) {
				return $listener(...$args);
			}
			$types = array_values(
				array_unique(
					array_map(
						static fn(EntityInterface $node): string => $node->bundle(),
						$args[0],
					),
				),
			);
			return $listener($args[0], $types);
		};
	}

	/**
	 * Tells whether a procedural listener is a Drupal 7 implementation with this many required
	 * arguments.
	 *
	 * A Drupal 11 implementation types its first parameter, so an untyped first parameter marks the
	 * Drupal 7 form.
	 */
	private static function takesDrupalSevenArguments(mixed $listener, int $required): bool
	{
		if (!is_string($listener)) {
			return false;
		}
		$function = new \ReflectionFunction($listener);
		if ($function->getNumberOfRequiredParameters() < $required) {
			return false;
		}
		// drupal 7 typed the edit array as array; drupal 11 types the first argument by a class
		$type = $function->getParameters()[0]->getType();
		return $type === null || ($type instanceof \ReflectionNamedType && $type->isBuiltin());
	}

	/**
	 * Hands a procedural Drupal 7 views hook the view as Drupal 7 shaped it.
	 *
	 * Only a function with no type on its first parameter gets the object, so an implementation
	 * written for Drupal 11 keeps the executable. A Drupal 11 implementation typed for an executable
	 * is skipped and recorded when the caller passes a Drupal 7 view object. The other arguments
	 * stay references to the caller's variables, so `&$args` and `&$output` still write through.
	 */
	private static function withMenuArray(callable $listener): callable
	{
		// drupal 7 passed the menu as an array; a drupal 8 implementation is typed for the entity
		return static function (mixed ...$args) use ($listener) {
			if (is_string($listener) && ($args[0] ?? null) instanceof Menu) {
				$args[0] = [
					'menu_name' => (string) $args[0]->id(),
					'title' => (string) $args[0]->label(),
					'description' => $args[0]->getDescription(),
				];
			}
			return $listener(...$args);
		};
	}

	private static function withStyleArray(callable $listener): callable
	{
		// drupal 7 passed the style as an array; a drupal 8 implementation is typed for the entity
		return static function (mixed ...$args) use ($listener) {
			if (is_string($listener) && ($args[0] ?? null) instanceof ImageStyle) {
				$args[0] = _image_d7_style_array($args[0]);
			}
			return $listener(...$args);
		};
	}

	private static function withViewObject(callable $listener): callable
	{
		return static function (mixed &...$args) use ($listener) {
			$function = new \ReflectionFunction(\Closure::fromCallable($listener));
			$type = ($function->getParameters()[0] ?? null)?->getType();
			if (
				is_object($args[0] ?? null) &&
				$type instanceof \ReflectionNamedType &&
				!$type->isBuiltin() &&
				!is_a($args[0], $type->getName())
			) {
				CompatibilityRecord::note(
					'views hook',
					CompatibilityRecord::REFUSED,
					$function->getName() .
						' skipped: it takes a Drupal 11 view and got ' .
						get_debug_type($args[0]),
				);
				return null;
			}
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
		$extension = $this->getModule($module);
		if (is_file($this->root . '/' . $extension->getPath() . "/$module.info")) {
			return true;
		}
		if (!Drupal::hasContainer() || !Drupal::hasService('info_parser')) {
			return false;
		}
		// this one file only: building the extension list runs hooks, which ask this again
		$info = Drupal::service('info_parser')->parse(
			$this->root . '/' . $extension->getPathname(),
		);
		return ($info['anachron_core_requirement'] ?? null) === '(none)' && !isset($info['core']);
	}

	/**
	 * Wraps each Drupal 7 implementation so a throw is recorded and the hook goes on.
	 *
	 * An access hook denies on a throw, never allows. Drupal 8 and later implementations pass
	 * through unwrapped, so their errors still reach the caller.
	 */
	private function guardDrupalSeven(string $hook, callable $callback): callable
	{
		return function (callable $listener, string $module) use ($hook, $callback): void {
			// a wrapper hides the signature, which callers read to pick the argument of a later core
			if (!isset($this->moduleList[$module]) || !$this->isDrupalSevenModule($module)) {
				$callback($listener, $module);
				return;
			}
			$run = fn(array $args): mixed => $this->runGuarded($hook, $module, $listener, $args);
			// by-reference parameters default to null so a caller may pass fewer arguments; the
			// slice keeps only the ones the caller passed
			$callback(
				match (self::leadingReferences($listener)) {
					0 => function (mixed ...$args) use ($run): mixed {
						return $run($args);
					},
					1 => function (mixed &$a = null, mixed ...$rest) use ($run): mixed {
						return $run(array_slice([&$a, ...$rest], 0, func_num_args()));
					},
					2 => function (mixed &$a = null, mixed &$b = null, mixed ...$rest) use (
						$run,
					): mixed {
						return $run(array_slice([&$a, &$b, ...$rest], 0, func_num_args()));
					},
					default => function (
						mixed &$a = null,
						mixed &$b = null,
						mixed &$c = null,
						mixed ...$rest,
					) use ($run): mixed {
						return $run(array_slice([&$a, &$b, &$c, ...$rest], 0, func_num_args()));
					},
				},
				$module,
			);
		};
	}

	/**
	 * Calls a Drupal 7 listener; a throw is recorded and gives the fallback.
	 *
	 * @param array<int, mixed> $args
	 *   The arguments; references stay references.
	 */
	private function runGuarded(
		string $hook,
		string $module,
		callable $listener,
		array $args,
	): mixed {
		try {
			return $listener(...$args);
		} catch (\Throwable $error) {
			DrupalSevenFailure::record("$module $hook", $error);
			return self::failClosed($hook, $args);
		}
	}

	/**
	 * The value a throwing Drupal 7 implementation leaves behind, chosen so that a failure denies.
	 *
	 * An access hook answers forbidden. node_access_records answers one deny record, because an
	 * empty list makes core publish the node. file_download answers -1 (denied). A query alter on
	 * an access-tagged query adds a condition that matches nothing. Other hooks keep what they had.
	 *
	 * @param array<int, mixed> $args
	 *   The arguments the implementation was called with.
	 */
	private static function failClosed(string $hook, array $args): mixed
	{
		if (str_ends_with($hook, '_access')) {
			return AccessResult::forbidden();
		}
		if ($hook === 'node_access_records') {
			return [
				[
					'realm' => 'anachron_failed',
					'gid' => 0,
					'grant_view' => 0,
					'grant_update' => 0,
					'grant_delete' => 0,
				],
			];
		}
		if ($hook === 'file_download') {
			return -1;
		}
		$query = $args[0] ?? null;
		if (!($query instanceof SelectInterface)) {
			return null;
		}
		// an extender keeps its tags on the select it wraps, and tag names are the array keys
		$inner = $query;
		while ($inner instanceof SelectExtender) {
			$inner = (fn(): SelectInterface => $this->query)->call($inner);
		}
		$tags =
			$hook === 'query_alter'
				? array_map(
					'strval',
					array_keys((fn(): array => $this->alterTags ?? [])->call($inner)),
				)
				: (str_starts_with($hook, 'query_') && str_ends_with($hook, '_alter')
					? [substr($hook, 6, -6)]
					: []);
		if (
			array_filter($tags, static fn(string $tag): bool => str_ends_with($tag, '_access')) !==
			[]
		) {
			$query->where('1 = 0');
		}
		return null;
	}

	/**
	 * Counts the leading parameters a listener takes by reference, which a wrapper must take the same way.
	 *
	 * A by-reference variadic counts as three, the most a wrapper declares. A caller that passes a
	 * temporary to a by-reference parameter fails at the call, so the wrapper cannot take more.
	 */
	private static function leadingReferences(callable $listener): int
	{
		$count = 0;
		foreach (
			(new \ReflectionFunction(\Closure::fromCallable($listener)))->getParameters()
			as $parameter
		) {
			if (!$parameter->isPassedByReference()) {
				break;
			}
			if ($parameter->isVariadic()) {
				return 3;
			}
			$count++;
		}
		return min($count, 3);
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
		return \Drupal::hasContainer() && LegacyEntityTypes::isCore($match[1]);
	}

	private function isLoadHookWithoutDrupalSeven(string $hook): bool
	{
		if (!str_ends_with($hook, '_load')) {
			return false;
		}
		$type = substr($hook, 0, -5);
		return !in_array($type, self::D7_LOAD_HOOKS, true) &&
			\Drupal::hasContainer() &&
			LegacyEntityTypes::isCore($type);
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

<?php

declare(strict_types=1);

use Drupal\Core\Extension\ModuleExtensionList;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupflare\Anachron\Drupal\Extension\BuildModules;
use Drupflare\Anachron\Drupal\Extension\HookDepthGuard;
use Drupflare\Anachron\Drupal\Extension\LegacyStrings;
use Drupflare\Anachron\Drupal\Extension\ModuleAliases;
use Drupflare\Anachron\Php\PhaseTrace;

/**
 * @param string|string[] $type
 */
function drupal_alter(
	string|array $type,
	mixed &$data,
	mixed &$context1 = null,
	mixed &$context2 = null,
	mixed &$context3 = null,
): void {
	$label = is_array($type) ? implode(',', $type) : $type;
	if ($label === 'ctools_plugin_pre' && is_array($data)) {
		PhaseTrace::call(
			'plugin ' .
				($data['plugin type'] ?? '?') .
				':' .
				($data['name'] ?? '?') .
				' of ' .
				($data['module'] ?? '?'),
		);
	} else {
		PhaseTrace::call('alter ' . $label);
	}
	HookDepthGuard::enter('alter ' . $label);
	try {
		\Drupal::moduleHandler()->alter($type, $data, $context1, $context2);
		// Drupal 7 applied theme alters only once a theme was set; Drupal 11 would pick one here,
		// which loads the user, runs entity load hooks and can reach this function again
		HookDepthGuard::mark('module-alters');
		if (
			\Drupal::theme()->hasActiveTheme() ||
			!empty($GLOBALS['conf']['anachron_diag_theme_alter'])
		) {
			\Drupal::theme()->alter($type, $data, $context1, $context2);
		}
		if (is_array($data) && array_filter((array) $type, LegacyStrings::applies(...)) !== []) {
			$data = LegacyStrings::plain($data);
		}
	} finally {
		HookDepthGuard::leave();
	}
}

function module_exists(string $module): bool
{
	// drupal 7 core modules that drupal 11 ships under another name
	$module =
		['list' => 'options', 'menu' => 'menu_ui'][$module] ?? ModuleAliases::resolve($module);
	if (!\Drupal::hasContainer()) {
		$building = BuildModules::has($module);
		if ($building !== null) {
			return $building;
		}
	}
	return \Drupal::moduleHandler()->moduleExists($module);
}

function module_hook(string $module, string $hook): bool
{
	$module = ModuleAliases::resolve($module);
	if (!\Drupal::hasContainer() && BuildModules::names() !== null) {
		return BuildModules::hasHook($module, $hook);
	}
	return \Drupal::moduleHandler()->hasImplementations($hook, $module);
}

/**
 * @return string[]
 */
function module_implements(string $hook, bool $sort = false, bool $reset = false): array
{
	PhaseTrace::call('module_implements ' . $hook . ($reset ? ' reset' : ''));
	if (!\Drupal::hasContainer() && BuildModules::names() !== null) {
		$implementations = BuildModules::implementations($hook);
		if ($sort) {
			sort($implementations);
		}
		return $implementations;
	}
	$module_handler = \Drupal::moduleHandler();
	if ($reset) {
		$module_handler->resetImplementations();
		$sorted = [];
	}
	$implementations = [];
	$module_handler->invokeAllWith($hook, static function (callable $listener, string $module) use (
		&$implementations,
		$hook,
	): void {
		// Drupal 7 callers build MODULE_HOOK from each name, so a class-method implementation is left out
		if (is_string($listener) || function_exists($module . '_' . $hook)) {
			$implementations[] = $module;
		}
	});
	$implementations = array_values(array_unique($implementations));
	if ($sort) {
		$sorted = &drupal_static(__FUNCTION__, []);
		if (!isset($sorted[$hook])) {
			$sorted[$hook] = $implementations;
			sort($sorted[$hook]);
		}
		return $sorted[$hook];
	}
	return $implementations;
}

function module_invoke(string $module, string $hook): mixed
{
	PhaseTrace::call("module_invoke $module $hook");
	$module = ModuleAliases::resolve($module);
	$args = func_get_args();
	unset($args[0], $args[1]);
	if (!\Drupal::hasContainer() && BuildModules::names() !== null) {
		return BuildModules::invoke($module, $hook, $args);
	}
	$args = anachron_entity_hook_args($hook, $args);
	HookDepthGuard::enter("invoke $module $hook");
	try {
		return \Drupal::moduleHandler()->invoke($module, $hook, $args);
	} finally {
		HookDepthGuard::leave();
	}
}

/**
 * Gives core's typed entity hooks the entities behind the Drupal 7 views a caller passed.
 *
 * @param array<int, mixed> $args
 *
 * @return array<int, mixed>
 */
function anachron_entity_hook_args(string $hook, array $args): array
{
	$typed =
		'/^(entity|node|user|comment|taxonomy_term|file)_(presave|insert|update|predelete|delete|view|prepare_view|access)$/';
	if (preg_match($typed, $hook) !== 1) {
		return $args;
	}
	return array_map(
		static fn(mixed $arg): mixed => is_array($arg)
			? array_map(LegacyEntity::unwrap(...), $arg)
			: LegacyEntity::unwrap($arg),
		$args,
	);
}

/**
 * @return array<int, mixed>
 */
function module_invoke_all(string $hook): array
{
	PhaseTrace::call('module_invoke_all ' . $hook);
	$args = func_get_args();
	unset($args[0]);
	if (!\Drupal::hasContainer() && BuildModules::names() !== null) {
		$return = [];
		foreach (BuildModules::implementations($hook) as $module) {
			$result = BuildModules::invoke($module, $hook, $args);
			if (is_array($result)) {
				$return = array_merge_recursive($return, $result);
			} elseif (isset($result)) {
				$return[] = $result;
			}
		}
		return $return;
	}
	$args = anachron_entity_hook_args($hook, $args);
	HookDepthGuard::enter('invoke_all ' . $hook);
	try {
		$result = \Drupal::moduleHandler()->invokeAll($hook, $args);
	} finally {
		HookDepthGuard::leave();
	}
	PhaseTrace::call('done invoke_all ' . $hook);
	return LegacyStrings::applies($hook) ? LegacyStrings::plain($result) : $result;
}

/**
 * @param array<string, array{filename: string}> $fixed_list
 * @return string[]
 */
function module_list(
	bool $refresh = false,
	bool $bootstrap_refresh = false,
	bool $sort = false,
	?array $fixed_list = null,
): array {
	if ($fixed_list === null && !\Drupal::hasContainer()) {
		$names = BuildModules::names();
		if ($names !== null) {
			$list = array_combine($names, $names);
			if ($sort) {
				ksort($list);
			}
			return $list;
		}
	}
	if ($fixed_list !== null) {
		$moduleExtensionList = \Drupal::service('extension.list.module');
		assert($moduleExtensionList instanceof ModuleExtensionList);
		$moduleNames = array_keys($fixed_list);
		$newList = array_map(
			static fn(string $name) => $moduleExtensionList->get($name),
			$moduleNames,
		);
		\Drupal::moduleHandler()->setModuleList(array_combine($moduleNames, $newList));
	}
	$list = array_keys(\Drupal::moduleHandler()->getModuleList());
	$list = array_combine($list, $list);

	if ($sort) {
		ksort($list);
	}
	return $list;
}

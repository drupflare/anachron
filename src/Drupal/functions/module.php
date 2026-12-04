<?php

declare(strict_types=1);

use Drupal\Core\Extension\ModuleExtensionList;
use Drupflare\Anachron\Drupal\Extension\BuildModules;
use Drupflare\Anachron\Drupal\Extension\ModuleAliases;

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
	\Drupal::moduleHandler()->alter($type, $data, $context1, $context2);
	\Drupal::theme()->alter($type, $data, $context1, $context2);
}

function module_exists(string $module): bool
{
	$module = ModuleAliases::resolve($module);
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
	): void {
		$implementations[] = $module;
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
	$args = func_get_args();
	unset($args[0], $args[1]);
	if (!\Drupal::hasContainer() && BuildModules::names() !== null) {
		return BuildModules::invoke($module, $hook, $args);
	}
	return \Drupal::moduleHandler()->invoke($module, $hook, $args);
}

/**
 * @return array<int, mixed>
 */
function module_invoke_all(string $hook): array
{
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
	return \Drupal::moduleHandler()->invokeAll($hook, $args);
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

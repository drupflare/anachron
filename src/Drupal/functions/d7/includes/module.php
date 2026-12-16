<?php

/**
 * @file
 * Drupal 7 functions from includes/module.
 */

declare(strict_types=1);

use Drupal\Core\Extension\MissingDependencyException;
use Drupal\Core\Extension\ModuleUninstallValidatorException;

if (!function_exists('drupal_required_modules')) {
	/**
	 * Returns the required modules, as Drupal 7's drupal_required_modules() did.
	 *
	 * @return string[]
	 *   The installation profile followed by every module whose info marks it as required.
	 */
	function drupal_required_modules()
	{
		$required = [drupal_get_profile()];
		foreach (Drupal::service('extension.list.module')->getList() as $name => $extension) {
			if (!empty($extension->info['required'])) {
				$required[] = $name;
			}
		}
		return $required;
	}
}

if (!function_exists('module_enable')) {
	/**
	 * Enables modules, as Drupal 7's module_enable() did.
	 *
	 * @param string[] $module_list
	 *   The modules to enable.
	 * @param bool $enable_dependencies
	 *   Whether to enable the modules they need.
	 *
	 * @return bool
	 *   False when a module does not exist or a dependency is missing, otherwise true.
	 */
	function module_enable($module_list, $enable_dependencies = true)
	{
		$modules = array_values(array_unique((array) $module_list));
		$extensions = \Drupal::service('extension.list.module');
		foreach ($modules as $module) {
			if (!$extensions->exists($module)) {
				return false;
			}
		}
		try {
			\Drupal::service('module_installer')->install($modules, (bool) $enable_dependencies);
		} catch (MissingDependencyException) {
			return false;
		}
		return true;
	}
}

if (!function_exists('module_disable')) {
	/**
	 * Disables modules, as Drupal 7's module_disable() did.
	 *
	 * Drupal 11 has no disable state, so this uninstalls the modules. That drops their config
	 * and data, which Drupal 7 kept.
	 *
	 * @param string[] $module_list
	 *   The modules to disable.
	 * @param bool $disable_dependents
	 *   Whether to disable the modules that need them.
	 *
	 * @return bool
	 *   False when a module cannot be uninstalled, or when an enabled module needs one and
	 *   $disable_dependents is false. Otherwise true.
	 */
	function module_disable($module_list, $disable_dependents = true)
	{
		$modules = array_values(
			array_filter(
				array_unique((array) $module_list),
				fn($module) => \Drupal::moduleHandler()->moduleExists($module),
			),
		);
		if (!$modules) {
			return true;
		}
		if (!$disable_dependents) {
			$extensions = \Drupal::service('extension.list.module');
			$handler = \Drupal::moduleHandler();
			foreach ($modules as $module) {
				$dependents = array_keys($extensions->get($module)->required_by ?? []);
				foreach (array_diff($dependents, $modules) as $dependent) {
					if ($handler->moduleExists($dependent)) {
						return false;
					}
				}
			}
		}
		try {
			\Drupal::service('module_installer')->uninstall($modules, (bool) $disable_dependents);
		} catch (ModuleUninstallValidatorException) {
			return false;
		}
		return true;
	}
}

if (!function_exists('system_list_reset')) {
	/**
	 * Clears the cached module and theme lists, as Drupal 7's system_list_reset() did.
	 */
	function system_list_reset()
	{
		\Drupal::service('extension.list.module')->reset();
		\Drupal::service('extension.list.theme')->reset();
		cache_clear_all('bootstrap_modules', 'cache_bootstrap');
		cache_clear_all('system_list', 'cache_bootstrap');
		cache_clear_all('_drupal_file_scan_cache', 'cache_bootstrap');
	}
}

if (!function_exists('system_list')) {
	/**
	 * Returns the enabled modules, themes or module file paths, as Drupal 7's system_list() did.
	 *
	 * The bootstrap list is always empty. Drupal 7 flagged modules that load before the
	 * session, and Drupal 11 has no such flag. Module weights are 0 because Drupal 11 orders
	 * modules by dependency and name, not by a stored weight.
	 *
	 * @param string $type
	 *   One of bootstrap, module_enabled, theme or filepaths.
	 *
	 * @return array|null
	 *   The list for the type, or null for an unknown type.
	 */
	function system_list($type)
	{
		$lists = &drupal_static(__FUNCTION__);

		if ($type == 'bootstrap') {
			return [];
		}
		if (!isset($lists)) {
			$lists = [
				'module_enabled' => [],
				'theme' => list_themes(),
				'filepaths' => [],
			];
			$moduleList = \Drupal::service('extension.list.module');
			foreach (\Drupal::moduleHandler()->getModuleList() as $name => $module) {
				$lists['module_enabled'][$name] = (object) [
					'name' => $name,
					'type' => 'module',
					'filename' => $module->getPathname(),
					'status' => 1,
					'weight' => 0,
					'info' => $moduleList->getExtensionInfo($name),
				];
				$lists['filepaths'][] = [
					'type' => 'module',
					'name' => $name,
					'filepath' => $module->getPathname(),
				];
			}
			foreach ($lists['theme'] as $name => $theme) {
				if (!empty($theme->status)) {
					$lists['filepaths'][] = [
						'type' => 'theme',
						'name' => $name,
						'filepath' => \Drupal::service('extension.list.theme')->getPathname($name),
					];
				}
			}
		}

		return $lists[$type] ?? null;
	}
}

if (!function_exists('_module_build_dependencies')) {
	/**
	 * Adds the requires, required_by and sort values to module files, as Drupal 7 did.
	 *
	 * @param object[] $files
	 *   The module files keyed by name, with 'info' and 'name'.
	 *
	 * @return object[]
	 *   The files with the dependency values set.
	 */
	function _module_build_dependencies($files)
	{
		$graph = [];
		foreach ($files as $file) {
			$graph[$file->name]['edges'] = [];
			if (isset($file->info['dependencies']) && is_array($file->info['dependencies'])) {
				foreach ($file->info['dependencies'] as $dependency) {
					$dependency_data = drupal_parse_dependency($dependency);
					$graph[$file->name]['edges'][$dependency_data['name']] = $dependency_data;
				}
			}
		}

		_anachron_d7_graph_depth_first_search($graph);

		foreach ($graph as $module => $data) {
			$files[$module]->required_by = $data['reverse_paths'] ?? [];
			$files[$module]->requires = $data['paths'] ?? [];
			$files[$module]->sort = $data['weight'];
		}
		return $files;
	}
}

if (!function_exists('module_load_all')) {
	/**
	 * Loads every enabled module's file, as Drupal 7's module_load_all() did.
	 *
	 * Drupal 11 has loaded the module files when the container is built, so this loads any
	 * that are missing and keeps Drupal 7's flag. A null argument only reads the flag.
	 *
	 * @param bool|null $bootstrap
	 *   True for the bootstrap modules only, which is read as a request to load none more.
	 *   Null reports whether a full load has run.
	 *
	 * @return bool
	 *   True once a full load has run.
	 */
	function module_load_all($bootstrap = false)
	{
		static $has_run = false;
		if (isset($bootstrap)) {
			\Drupal::moduleHandler()->loadAll();
			$has_run = !$bootstrap;
		}
		return $has_run;
	}
}

if (!function_exists('module_load_all_includes')) {
	/**
	 * Loads an include file of each enabled module, as Drupal 7's module_load_all_includes() did.
	 *
	 * @param string $type
	 *   The include's extension, without the dot.
	 * @param string|null $name
	 *   The include's base name, or null for the module's own name.
	 */
	function module_load_all_includes($type, $name = null)
	{
		foreach (module_list() as $module) {
			module_load_include($type, $module, $name);
		}
	}
}

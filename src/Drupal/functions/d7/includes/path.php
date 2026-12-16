<?php

/**
 * @file
 * Drupal 7 functions from includes/path.
 */

declare(strict_types=1);

if (!function_exists('drupal_get_path_alias')) {
	/**
	 * Returns the alias for an internal path, as Drupal 7's drupal_get_path_alias() did.
	 *
	 * @param string|null $path
	 *   The internal path. Null or empty means the current request path.
	 * @param string|null $path_language
	 *   The language code to look the alias up in.
	 *
	 * @return string
	 *   The alias without a leading slash, or the input path when no alias exists.
	 */
	function drupal_get_path_alias($path = null, $path_language = null)
	{
		if ($path === null || $path === '') {
			$path = request_path();
		}
		$alias = Drupal::service('path_alias.manager')->getAliasByPath(
			'/' . ltrim($path, '/'),
			$path_language,
		);
		return ltrim($alias, '/');
	}
}

if (!function_exists('drupal_get_normal_path')) {
	/**
	 * Returns the internal path for an alias, as Drupal 7's drupal_get_normal_path() did.
	 *
	 * Modules that implement hook_url_inbound_alter() are called in reverse module order.
	 *
	 * @param string $path
	 *   The alias or internal path.
	 * @param string|null $path_language
	 *   The language code to look the alias up in.
	 *
	 * @return string
	 *   The internal path, without a leading slash.
	 */
	function drupal_get_normal_path($path, $path_language = null)
	{
		$original_path = $path;
		$source = Drupal::service('path_alias.manager')->getPathByAlias(
			'/' . ltrim($path, '/'),
			$path_language,
		);
		$path = ltrim($source, '/');

		drupal_alter('url_inbound_alter', $path, $original_path, $path_language);
		return $path;
	}
}

if (!function_exists('drupal_lookup_path')) {
	/**
	 * Looks up an alias or a source path, as Drupal 7's drupal_lookup_path() did.
	 *
	 * @param string $action
	 *   The action: wipe clears the alias cache, alias finds the alias of an internal path and
	 *   source finds the internal path of an alias.
	 * @param string $path
	 *   The path to look up.
	 * @param string|null $path_language
	 *   The language code to look the path up in.
	 *
	 * @return string|false
	 *   The alias or source path without a leading slash, or false when there is none.
	 */
	function drupal_lookup_path($action, $path = '', $path_language = null)
	{
		if ($action === 'wipe') {
			\Drupal::service('path_alias.manager')->cacheClear();
		} elseif ($path !== '' && $action === 'alias') {
			$alias = drupal_get_path_alias($path, $path_language);
			return $alias !== ltrim($path, '/') ? $alias : false;
		} elseif ($path !== '' && $action === 'source') {
			$source = \Drupal::service('path_alias.manager')->getPathByAlias(
				'/' . ltrim($path, '/'),
				$path_language,
			);
			return $source !== '/' . ltrim($path, '/') ? ltrim($source, '/') : false;
		}
		return false;
	}
}

if (!function_exists('drupal_is_front_page')) {
	/**
	 * Tells whether the current page is the front page, as Drupal 7's drupal_is_front_page() did.
	 *
	 * @return bool
	 *   True on the front page.
	 */
	function drupal_is_front_page()
	{
		return Drupal::service('path.matcher')->isFrontPage();
	}
}

if (!function_exists('drupal_match_path')) {
	/**
	 * Matches a path against newline-separated patterns, as Drupal 7's drupal_match_path() did.
	 *
	 * @param string $path
	 *   The path to test, without a leading slash.
	 * @param string $patterns
	 *   Patterns with * as a wildcard and <front> for the front page.
	 *
	 * @return bool
	 *   True when a pattern matches.
	 */
	function drupal_match_path($path, $patterns)
	{
		return Drupal::service('path.matcher')->matchPath($path, $patterns);
	}
}

if (!function_exists('drupal_valid_path')) {
	/**
	 * Tells whether a path is a valid Drupal path, as Drupal 7's drupal_valid_path() did.
	 *
	 * With $dynamic_allowed, a path with % placeholders is checked against the route paths, with
	 * each % standing for one route segment. Other paths go through the path validator.
	 *
	 * @param string $path
	 *   The path to check.
	 * @param bool $dynamic_allowed
	 *   Whether paths with % placeholders are accepted.
	 *
	 * @return bool
	 *   True when the path is valid.
	 */
	function drupal_valid_path($path, $dynamic_allowed = false)
	{
		if ($path === '<front>' || url_is_external($path)) {
			return true;
		}
		if ($dynamic_allowed && preg_match('/\/%/', $path)) {
			$pattern = str_replace('%', '[^/]+', preg_quote('/' . ltrim($path, '/'), '@'));
			foreach (Drupal::service('router.route_provider')->getAllRoutes() as $route) {
				$routePath = preg_replace(
					'@\{[^}]+\}@',
					'[^/]+',
					preg_quote($route->getPath(), '@'),
				);
				if (
					preg_match('@^' . $routePath . '$@', $pattern) === 1 ||
					$route->getPath() === '/' . ltrim($path, '/')
				) {
					return true;
				}
			}
			return false;
		}
		return Drupal::service('path.validator')->isValid($path);
	}
}

if (!function_exists('path_load')) {
	/**
	 * Loads a URL alias, as Drupal 7's path_load() did.
	 *
	 * @param int|string|array $conditions
	 *   A pid, a source path, or an array of conditions.
	 *
	 * @return array|false
	 *   The alias with source, alias, pid and language, or false.
	 */
	function path_load($conditions)
	{
		if (is_numeric($conditions)) {
			$conditions = ['pid' => $conditions];
		} elseif (is_string($conditions)) {
			$conditions = ['source' => $conditions];
		} elseif (!is_array($conditions)) {
			return false;
		}
		$entities = \Drupal::entityTypeManager()
			->getStorage('path_alias')
			->loadByProperties(_legacy_path_properties($conditions));
		$entity = reset($entities);
		return $entity ? _legacy_path_array($entity) : false;
	}
}

if (!function_exists('path_save')) {
	/**
	 * Saves a URL alias, as Drupal 7's path_save() did.
	 *
	 * A source and alias without a leading slash are stored with one. A pid that matches no
	 * alias saves nothing, as Drupal 7 did.
	 *
	 * @param array $path
	 *   The alias with source and alias. Gets pid set on insert.
	 */
	function path_save(&$path)
	{
		$path += ['language' => LANGUAGE_NONE];
		$storage = \Drupal::entityTypeManager()->getStorage('path_alias');
		$values = [
			'path' => '/' . ltrim((string) $path['source'], '/'),
			'alias' => '/' . ltrim((string) $path['alias'], '/'),
			'langcode' => $path['language'],
		];
		if (!empty($path['pid'])) {
			$entity = $storage->load((int) $path['pid']);
			if ($entity === null) {
				return;
			}
			foreach ($values as $field => $value) {
				$entity->set($field, $value);
			}
			$entity->save();
			foreach (module_implements('path_update') as $module) {
				$hook = $module . '_path_update';
				$hook($path);
			}
			return;
		}
		$entity = $storage->create($values);
		$entity->save();
		$path['pid'] = $entity->id();
		foreach (module_implements('path_insert') as $module) {
			$hook = $module . '_path_insert';
			$hook($path);
		}
	}
}

if (!function_exists('path_delete')) {
	/**
	 * Deletes URL aliases, as Drupal 7's path_delete() did.
	 *
	 * @param int|array $criteria
	 *   A pid, or conditions. Every alias that matches is deleted.
	 */
	function path_delete($criteria)
	{
		if (!is_array($criteria)) {
			$criteria = ['pid' => $criteria];
		}
		$path = path_load($criteria);
		if (!isset($path['source'])) {
			return;
		}
		$storage = \Drupal::entityTypeManager()->getStorage('path_alias');
		foreach ($storage->loadByProperties(_legacy_path_properties($criteria)) as $entity) {
			$entity->delete();
		}
		foreach (module_implements('path_delete') as $module) {
			$hook = $module . '_path_delete';
			$hook($path);
		}
	}
}

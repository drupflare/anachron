<?php

/**
 * @file
 * Drupal 7 functions from includes/menu.
 */

declare(strict_types=1);

use Drupflare\Anachron\Drupal\Menu\LegacyMenu;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

if (!function_exists('menu_list_system_menus')) {
	/**
	 * Returns the names of the menus Drupal 7 defined itself, as menu_list_system_menus() did.
	 *
	 * These are Drupal 7 names. Drupal 11 menus use other IDs; see menu_load().
	 *
	 * @return array
	 *   Menu titles keyed by Drupal 7 menu name.
	 */
	function menu_list_system_menus()
	{
		return [
			'navigation' => 'Navigation',
			'management' => 'Management',
			'user-menu' => 'User menu',
			'main-menu' => 'Main menu',
		];
	}
}

if (!function_exists('menu_rebuild')) {
	/**
	 * Rebuilds the router from the hook_menu() registry, as Drupal 7's menu_rebuild() did.
	 */
	function menu_rebuild()
	{
		LegacyMenu::rebuild();
	}
}

if (!function_exists('menu_get_item')) {
	/**
	 * Returns the router item for a path, as Drupal 7's menu_get_item() did.
	 *
	 * @param string|null $path
	 *   The internal path. Defaults to the current path.
	 * @param array|null $router_item
	 *   A router item to store for the path.
	 *
	 * @return array|false
	 *   The router item, or false when no router item matches.
	 */
	function menu_get_item($path = null, $router_item = null)
	{
		return LegacyMenu::getItem($path, $router_item);
	}
}

if (!function_exists('menu_get_object')) {
	/**
	 * Returns the object a router item loaded, as Drupal 7's menu_get_object() did.
	 *
	 * @param string $type
	 *   The object type, such as 'node'.
	 * @param int $position
	 *   The path position the object was loaded from.
	 * @param string|null $path
	 *   The path. Defaults to the current path.
	 *
	 * @return mixed
	 *   The loaded object, or null.
	 */
	function menu_get_object($type = 'node', $position = 1, $path = null)
	{
		$item = LegacyMenu::getItem($path);
		if (
			$item &&
			isset($item['load_functions'][$position]) &&
			!empty($item['map'][$position]) &&
			$item['load_functions'][$position] == $type . '_load'
		) {
			return $item['map'][$position];
		}
		return null;
	}
}

if (!function_exists('menu_tree_output')) {
	/**
	 * Turns a menu tree into the render structure Drupal 7's menu_tree_output() returned.
	 *
	 * Hidden links are skipped. The subtree is kept for expanded links and links on the active
	 * trail. Attributes and theme hooks are the Drupal 7 defaults, without the per-link class
	 * rules.
	 *
	 * @param array $tree
	 *   A tree from menu_build_tree().
	 *
	 * @return array
	 *   Render elements keyed by mlid.
	 */
	function menu_tree_output($tree)
	{
		$build = [];
		foreach ($tree as $data) {
			$link = $data['link'];
			if (!empty($link['hidden']) || empty($link['access'])) {
				continue;
			}
			$element = [
				'#theme' => 'menu_link',
				'#attributes' => [],
				'#title' => $link['link_title'],
				'#href' => $link['link_path'],
				'#localized_options' => $link['options'] ?? [],
				'#below' => [],
				'#original_link' => $link,
				'#weight' => $link['weight'],
			];
			if (!empty($link['expanded']) || !empty($link['in_active_trail'])) {
				$element['#below'] = menu_tree_output($data['below']);
			}
			$build[$link['mlid']] = $element;
		}
		return $build;
	}
}

if (!function_exists('menu_tree_all_data')) {
	/**
	 * Returns the menu tree for a menu, as Drupal 7's menu_tree_all_data() did.
	 *
	 * The link argument is passed on as the active trail. Drupal 7 also used it to expand the
	 * link's children, which is not done here.
	 *
	 * @param string $menu_name
	 *   The Drupal 7 menu name.
	 * @param array|null $link
	 *   A link on the active trail, or null.
	 * @param int|null $max_depth
	 *   The deepest level to include.
	 *
	 * @return array
	 *   The tree, keyed by mlid.
	 */
	function menu_tree_all_data($menu_name, $link = null, $max_depth = null)
	{
		$parameters = [];
		if ($link !== null) {
			$parameters['active_trail'] = [(int) $link['mlid']];
		}
		if ($max_depth !== null) {
			$parameters['max_depth'] = $max_depth;
		}
		return LegacyMenu::buildTree($menu_name, $parameters);
	}
}

if (!function_exists('menu_tree_page_data')) {
	/**
	 * Returns the page tree for a menu, as Drupal 7's menu_tree_page_data() did.
	 *
	 * With $only_active_trail set, only the links on the active trail are kept at each level.
	 *
	 * @param string $menu_name
	 *   The Drupal 7 menu name.
	 * @param int|null $max_depth
	 *   The deepest level to include.
	 * @param bool $only_active_trail
	 *   Whether to keep only the links on the active trail.
	 *
	 * @return array
	 *   The tree, keyed by mlid.
	 */
	function menu_tree_page_data($menu_name, $max_depth = null, $only_active_trail = false)
	{
		$parameters = [
			'active_trail' => array_map(fn($link) => (int) $link['mlid'], menu_get_active_trail()),
		];
		if ($max_depth !== null) {
			$parameters['max_depth'] = $max_depth;
		}
		if ($only_active_trail) {
			$parameters['only_active_trail'] = true;
		}
		return LegacyMenu::buildTree($menu_name, $parameters);
	}
}

if (!function_exists('menu_build_tree')) {
	/**
	 * Builds a menu tree from the menu_links rows, as Drupal 7's menu_build_tree() did.
	 *
	 * @param string $menu_name
	 *   The Drupal 7 menu name.
	 * @param array $parameters
	 *   Options such as 'max_depth', 'min_depth', 'expanded' and 'conditions'.
	 *
	 * @return array
	 *   The tree, keyed by mlid.
	 */
	function menu_build_tree($menu_name, array $parameters = [])
	{
		return LegacyMenu::buildTree($menu_name, $parameters);
	}
}

if (!function_exists('menu_get_active_trail')) {
	/**
	 * Returns the menu links on the trail to the current page, as Drupal 7 did.
	 *
	 * The trail is the menu links whose router path is an ancestor of the current router item,
	 * from the root down. Drupal 7 kept an explicit trail, which is not kept here.
	 *
	 * @return array
	 *   Menu link rows, root first.
	 */
	function menu_get_active_trail()
	{
		$item = LegacyMenu::getItem();
		if (!$item) {
			return [];
		}
		$parts = explode('/', $item['path']);
		$trail = [];
		for ($i = 1; $i <= count($parts); $i++) {
			$ancestor = implode('/', array_slice($parts, 0, $i));
			$rows = LegacyMenu::fetch(
				db_select('menu_links')->fields('menu_links')->condition('router_path', $ancestor),
			);
			if ($rows) {
				$trail[] = $rows[0];
			}
		}
		return $trail;
	}
}

if (!function_exists('menu_contextual_links')) {
	/**
	 * Returns the contextual links under a path, as Drupal 7's menu_contextual_links() did.
	 *
	 * Contextual links are the router items below the parent path that are marked
	 * MENU_CONTEXT_INLINE. The argument list is not substituted into the links.
	 *
	 * @param string $module
	 *   The module that asks for the links. Unused, as in Drupal 7.
	 * @param string $parent_path
	 *   The router path whose children are wanted.
	 * @param array $args
	 *   The path arguments. Unused here.
	 *
	 * @return array
	 *   Router rows keyed by path.
	 */
	function menu_contextual_links($module, $parent_path, $args)
	{
		$rows = LegacyMenu::fetch(
			db_select('menu_router')
				->fields('menu_router')
				->condition('path', $parent_path . '/%', 'LIKE')
				->condition('context', MENU_CONTEXT_INLINE, '='),
		);
		$links = [];
		foreach ($rows as $row) {
			$links[$row['path']] = $row;
		}
		return $links;
	}
}

if (!function_exists('menu_link_load')) {
	/**
	 * Loads a menu link by mlid, as Drupal 7's menu_link_load() did.
	 *
	 * @param int|string $mlid
	 *   The menu link ID.
	 *
	 * @return array|false
	 *   The link with its router columns, or false.
	 */
	function menu_link_load($mlid)
	{
		return is_numeric($mlid) ? LegacyMenu::linkLoad((int) $mlid) : false;
	}
}

if (!function_exists('menu_link_save')) {
	/**
	 * Saves a menu link, as Drupal 7's menu_link_save() did.
	 *
	 * Each save also writes the link as a menu_link_content entity. Its uuid is kept in the
	 * link's options under 'anachron_uuid'.
	 *
	 * @param array $item
	 *   The link. Gets mlid, plid, depth, p1 to p9 and router_path set.
	 * @param array $existing_item
	 *   The stored row, when the caller has it.
	 * @param array $parent_candidates
	 *   Parent rows keyed by mlid.
	 *
	 * @return int|false
	 *   The mlid, or false when the link would be deeper than the maximum depth.
	 */
	function menu_link_save(&$item, $existing_item = [], $parent_candidates = [])
	{
		return LegacyMenu::linkSave($item, $existing_item, $parent_candidates);
	}
}

if (!function_exists('menu_link_delete')) {
	/**
	 * Deletes menu links by mlid, or by path when no mlid is given, as Drupal 7 did.
	 *
	 * @param int|null $mlid
	 *   The menu link ID, or null to use $path.
	 * @param string|null $path
	 *   The link path.
	 */
	function menu_link_delete($mlid, $path = null)
	{
		LegacyMenu::linkDelete($mlid === null ? null : (int) $mlid, $path);
	}
}

if (!function_exists('menu_cache_clear_all')) {
	/**
	 * Clears the menu caches, as Drupal 7's menu_cache_clear_all() did.
	 *
	 * Clears the menu link, local task and local action plugin definitions and the cache.menu bin.
	 */
	function menu_cache_clear_all()
	{
		LegacyMenu::menuCacheClear();
	}
}

if (!function_exists('drupal_help_arg')) {
	/**
	 * Pads a menu argument array to the maximum menu depth, as Drupal 7's drupal_help_arg() did.
	 *
	 * @param array $arg
	 *   The path arguments.
	 *
	 * @return array
	 *   The arguments followed by empty strings up to twelve entries.
	 */
	function drupal_help_arg($arg = [])
	{
		return $arg + ['', '', '', '', '', '', '', '', '', '', '', ''];
	}
}

if (!function_exists('theme_menu_tree')) {
	/**
	 * Returns the HTML of a menu tree, as Drupal 7's theme_menu_tree() did.
	 *
	 * @param array $variables
	 *   Contains tree, the rendered menu items.
	 *
	 * @return string
	 *   The menu list markup.
	 */
	function theme_menu_tree($variables)
	{
		return '<ul class="menu">' . $variables['tree'] . '</ul>';
	}
}

if (!function_exists('menu_unserialize')) {
	/**
	 * Unserializes router arguments and swaps path positions for their values, as Drupal 7 did.
	 *
	 * @param string|null $data
	 *   The serialized array. An integer entry is a path position.
	 * @param array $map
	 *   The path arguments, possibly with loaded objects.
	 *
	 * @return array
	 *   The arguments, or an empty array when the data is empty.
	 */
	function menu_unserialize($data, $map)
	{
		return LegacyMenu::unserializeArguments(is_string($data) ? $data : null, $map);
	}
}

if (!function_exists('menu_get_ancestors')) {
	/**
	 * Returns the router paths that could match a path, as Drupal 7's menu_get_ancestors() did.
	 *
	 * @param string[] $parts
	 *   The path split on slashes.
	 *
	 * @return string[]
	 *   The candidate router paths, with '%' for wildcard positions.
	 */
	function menu_get_ancestors($parts)
	{
		return LegacyMenu::getAncestors($parts);
	}
}

if (!function_exists('_menu_item_localize')) {
	/**
	 * Translates the title and description of a router item or menu link, as Drupal 7 did.
	 *
	 * @param array $item
	 *   The router item or menu link. Its title, description and localized_options are set in place.
	 * @param array $map
	 *   The path arguments, used by the title arguments.
	 * @param bool $link_translate
	 *   True for a menu link. A customized link title is kept.
	 */
	function _menu_item_localize(&$item, $map, $link_translate = false)
	{
		$callback = $item['title_callback'];
		$item['localized_options'] = $item['options'];
		// Old menu links store class as a string; rendering expects an array.
		if (
			isset($item['options']['attributes']['class']) &&
			is_string($item['options']['attributes']['class'])
		) {
			$item['localized_options']['attributes']['class'] = explode(
				' ',
				$item['options']['attributes']['class'],
			);
		}
		if (!$link_translate || $item['title'] == $item['link_title']) {
			$args = empty($item['title_arguments'])
				? []
				: menu_unserialize($item['title_arguments'], $map);
			if ($callback == 't') {
				$item['title'] = _anachron_d7_translate($item['title'], $args);
			} elseif ($callback && function_exists($callback)) {
				$item['title'] = empty($item['title_arguments'])
					? $callback($item['title'])
					: call_user_func_array($callback, $args);
				if ($callback == 'check_plain') {
					$item['localized_options']['html'] = true;
				}
			}
		} elseif ($link_translate) {
			$item['title'] = $item['link_title'];
		}

		if (!empty($item['description'])) {
			$original_description = $item['description'];
			$item['description'] = _anachron_d7_translate($item['description']);
			if (
				$link_translate &&
				isset($item['options']['attributes']['title']) &&
				$item['options']['attributes']['title'] == $original_description
			) {
				$item['localized_options']['attributes']['title'] = $item['description'];
			}
		}
	}
}

if (!function_exists('_menu_link_map_translate')) {
	/**
	 * Fills the path map with the to_arg helper functions, as Drupal 7's _menu_link_map_translate().
	 *
	 * @param array $map
	 *   The path arguments, changed in place.
	 * @param string|array $to_arg_functions
	 *   The serialized map of path positions to helper function names.
	 */
	function _menu_link_map_translate(&$map, $to_arg_functions)
	{
		$to_arg_functions = is_string($to_arg_functions)
			? unserialize($to_arg_functions, ['allowed_classes' => false])
			: $to_arg_functions;
		foreach ($to_arg_functions as $index => $function) {
			$arg = $function(!empty($map[$index]) ? $map[$index] : '', $map, $index);
			if (!empty($map[$index]) || isset($arg)) {
				$map[$index] = $arg;
			} else {
				unset($map[$index]);
			}
		}
	}
}

if (!function_exists('_menu_translate')) {
	/**
	 * Checks access and translates a router item for a path, as Drupal 7's _menu_translate() did.
	 *
	 * @param array $router_item
	 *   The router item, changed in place.
	 * @param array $map
	 *   The path arguments.
	 * @param bool $to_arg
	 *   Whether to run the to_arg helper functions first.
	 *
	 * @return array|false
	 *   The path map with loaded objects, or false when an object cannot be loaded.
	 */
	function _menu_translate(&$router_item, $map, $to_arg = false)
	{
		if ($to_arg && !empty($router_item['to_arg_functions'])) {
			_menu_link_map_translate($map, $router_item['to_arg_functions']);
		}
		$result = LegacyMenu::translate($router_item, $map);
		if ($result !== false && $router_item['access']) {
			_menu_item_localize($router_item, $result);
		}
		return $result;
	}
}

if (!function_exists('_menu_link_translate')) {
	/**
	 * Prepares a menu link for display, as Drupal 7's _menu_link_translate() did.
	 *
	 * @param array $item
	 *   The menu link, changed in place.
	 * @param bool $translate
	 *   Whether to take dynamic path arguments from the active router item (breadcrumbs).
	 *
	 * @return array|false
	 *   The path map of the link, or false when the link has untranslated arguments.
	 */
	function _menu_link_translate(&$item, $translate = false)
	{
		if (!is_array($item['options'])) {
			$item['options'] = unserialize((string) $item['options'], ['allowed_classes' => false]);
		}
		if ($item['external']) {
			$item['access'] = 1;
			$map = [];
			$item['href'] = $item['link_path'];
			$item['title'] = $item['link_title'];
			$item['localized_options'] = $item['options'];
		} else {
			$map = explode('/', $item['link_path']);
			if (strpos($item['link_path'], '%') !== false) {
				if (!empty($item['to_arg_functions'])) {
					_menu_link_map_translate($map, $item['to_arg_functions']);
				} elseif ($translate && ($current_router_item = menu_get_item())) {
					// Only paths inside the active router path take over its argument map.
					if (strpos($current_router_item['path'], $item['link_path']) === 0) {
						$count = count($map);
						$map = array_slice($current_router_item['original_map'], 0, $count);
						$item['original_map'] = $map;
						if (isset($current_router_item['map'])) {
							$item['map'] = array_slice($current_router_item['map'], 0, $count);
						}
						unset($item['access']);
					}
				}
			}
			$item['href'] = implode('/', $map);

			if (strpos($item['href'], '%') !== false) {
				$item['access'] = false;
				return false;
			}
			if (!isset($item['access'])) {
				if (!empty($item['load_functions']) && !LegacyMenu::loadObjects($item, $map)) {
					$item['access'] = false;
					return false;
				}
				LegacyMenu::checkAccess($item, $map);
			}
			if ($item['access']) {
				_menu_item_localize($item, $map, true);
			}
		}

		if (!empty($item['options']['alter'])) {
			drupal_alter('translated_menu_link', $item, $map);
		}
		return $map;
	}
}

if (!function_exists('menu_execute_active_handler')) {
	/**
	 * Runs the page callback of the active path, as Drupal 7's menu_execute_active_handler() did.
	 *
	 * A missing or denied page throws the Symfony exception that Drupal 11 turns into a 404 or 403
	 * response. Without a delivery callback, the rendered page is written to the output.
	 *
	 * @param string|null $path
	 *   The internal path. Defaults to the current path.
	 * @param bool $deliver
	 *   Whether to deliver the page, or return the callback's result.
	 *
	 * @return mixed
	 *   The page callback's result when $deliver is false; null otherwise.
	 */
	function menu_execute_active_handler($path = null, $deliver = true)
	{
		$router_item = menu_get_item($path);
		if (!$router_item) {
			$result = MENU_NOT_FOUND;
		} elseif (!$router_item['access']) {
			$result = MENU_ACCESS_DENIED;
		} else {
			if ($router_item['include_file']) {
				require_once \Drupal::root() . '/' . $router_item['include_file'];
			}
			$result = call_user_func_array(
				$router_item['page_callback'],
				$router_item['page_arguments'],
			);
		}

		if (!$deliver) {
			return $result;
		}
		if ($result === MENU_NOT_FOUND) {
			throw new NotFoundHttpException();
		}
		if ($result === MENU_ACCESS_DENIED) {
			throw new AccessDeniedHttpException();
		}
		$delivery = $router_item ? $router_item['delivery_callback'] : null;
		if ($delivery && function_exists($delivery)) {
			$delivery($result);
			return null;
		}
		if (is_array($result)) {
			$result = \Drupal::service('renderer')->renderInIsolation($result);
		}
		echo (string) $result;
		return null;
	}
}

if (!function_exists('menu_get_names')) {
	/**
	 * Returns the names of the menus that have links, as Drupal 7's menu_get_names() did.
	 *
	 * @return string[]
	 *   The distinct menu names, sorted.
	 */
	function menu_get_names()
	{
		static $names;
		if (empty($names)) {
			LegacyMenu::ensureTables();
			$names = db_select('menu_links')
				->distinct()
				->fields('menu_links', ['menu_name'])
				->orderBy('menu_name')
				->execute()
				->fetchCol();
		}
		return $names;
	}
}

if (!function_exists('menu_main_menu')) {
	/**
	 * Returns the links of the main menu, as Drupal 7's menu_main_menu() did.
	 *
	 * @return array
	 *   The links, keyed as menu_navigation_links() keys them.
	 */
	function menu_main_menu()
	{
		return _anachron_d7_menu_navigation_links(
			variable_get('menu_main_links_source', 'main-menu'),
		);
	}
}

if (!function_exists('menu_secondary_menu')) {
	/**
	 * Returns the links of the secondary menu, as Drupal 7's menu_secondary_menu() did.
	 *
	 * When the secondary source is the main source, the second level of the main menu is used.
	 *
	 * @return array
	 *   The links.
	 */
	function menu_secondary_menu()
	{
		$main = variable_get('menu_main_links_source', 'main-menu');
		if (variable_get('menu_secondary_links_source', 'user-menu') == $main) {
			return _anachron_d7_menu_navigation_links($main, 1);
		}
		return _anachron_d7_menu_navigation_links(
			variable_get('menu_secondary_links_source', 'user-menu'),
			0,
		);
	}
}

if (!function_exists('menu_local_tabs')) {
	/**
	 * Returns a renderable element for the primary and secondary tabs, as Drupal 7 did.
	 *
	 * A level with one tab or none is left empty, as Drupal 7 did. The tabs are Drupal 11 render
	 * arrays rather than rendered HTML strings.
	 *
	 * @return array
	 *   A render array with '#theme' => 'menu_local_tasks'.
	 */
	function menu_local_tabs()
	{
		$primary = _anachron_d7_local_tasks_level(0);
		$secondary = _anachron_d7_local_tasks_level(1);
		return [
			'#theme' => 'menu_local_tasks',
			'#primary' => $primary['count'] > 1 ? $primary['tabs'] : '',
			'#secondary' => $secondary['count'] > 1 ? $secondary['tabs'] : '',
		];
	}
}

if (!function_exists('menu_local_actions')) {
	/**
	 * Returns the local actions of the current route, as Drupal 7's menu_local_actions() did.
	 *
	 * @return array|string
	 *   A render array of action links, or an empty string when there are none.
	 */
	function menu_local_actions()
	{
		$route = \Drupal::routeMatch()->getRouteName();
		$actions = \Drupal::service('plugin.manager.menu.local_action')->getActionsForRoute($route);
		if (!$actions) {
			return '';
		}
		return [
			'#theme' => 'item_list',
			'#items' => array_values($actions),
			'#attributes' => ['class' => ['action-links']],
		];
	}
}

if (!function_exists('menu_set_active_item')) {
	/**
	 * Sets the active path, as Drupal 7's menu_set_active_item() did.
	 *
	 * @param string $path
	 *   A Drupal path, not an alias.
	 */
	function menu_set_active_item($path)
	{
		\Drupal::service('path.current')->setPath($path);
		LegacyMenu::resetItems();
	}
}

if (!function_exists('menu_cache_clear')) {
	/**
	 * Clears the cached menu data, as Drupal 7's menu_cache_clear() did.
	 *
	 * Drupal 11 keeps one cache bin for all menus, so the name is not used and every menu is
	 * cleared. Drupal 7 cleared one menu at a time.
	 *
	 * @param string $menu_name
	 *   The menu name. Not used.
	 */
	function menu_cache_clear($menu_name = 'navigation')
	{
		LegacyMenu::menuCacheClear();
	}
}

if (!function_exists('menu_load_links')) {
	/**
	 * Returns the links of a menu ordered by weight, as Drupal 7's menu_load_links() did.
	 *
	 * @param string $menu_name
	 *   The Drupal 7 menu name.
	 *
	 * @return array[]
	 *   The link rows as arrays, with unserialized options.
	 */
	function menu_load_links($menu_name)
	{
		LegacyMenu::ensureTables();
		$links = LegacyMenu::fetch(
			db_select('menu_links', 'ml')
				->fields('ml')
				->condition('ml.menu_name', $menu_name)
				->orderBy('weight'),
		);
		foreach ($links as &$link) {
			$link['options'] = unserialize((string) $link['options'], ['allowed_classes' => false]);
		}
		unset($link);
		return $links;
	}
}

if (!function_exists('menu_get_router')) {
	/**
	 * Returns the router items keyed by path, as Drupal 7's menu_get_router() did.
	 *
	 * @return array[]
	 *   The router rows keyed by path, with their argument columns unserialized.
	 */
	function menu_get_router()
	{
		LegacyMenu::ensureTables();
		if (!variable_get('menu_masks')) {
			LegacyMenu::rebuild();
		}
		$menu = [];
		foreach (LegacyMenu::fetch(db_select('menu_router')->fields('menu_router')) as $row) {
			foreach (
				[
					'load_functions',
					'to_arg_functions',
					'access_arguments',
					'page_arguments',
					'theme_arguments',
					'title_arguments',
				]
				as $column
			) {
				if (isset($row[$column]) && is_string($row[$column]) && $row[$column] !== '') {
					$row[$column] = unserialize($row[$column], ['allowed_classes' => false]);
				}
			}
			$menu[$row['path']] = $row;
		}
		return $menu;
	}
}

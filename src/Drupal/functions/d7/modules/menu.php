<?php

/**
 * @file
 * Drupal 7 functions from modules/menu.
 */

declare(strict_types=1);

use Drupflare\Anachron\Drupal\Menu\LegacyMenu;

if (!function_exists('menu_parent_options')) {
	/**
	 * Returns the parent choices for a menu item, as Drupal 7's menu_parent_options() did.
	 *
	 * The keys are 'menu_name:mlid', with 'menu_name:0' for the menu root. The item and its
	 * children are left out.
	 *
	 * @param array $menus
	 *   Menu titles keyed by Drupal 7 menu name.
	 * @param array $item
	 *   The menu item being edited. Its mlid and children are excluded.
	 *
	 * @return array
	 *   Labels keyed by 'menu_name:mlid'.
	 */
	function menu_parent_options($menus, $item)
	{
		$exclude = (int) ($item['mlid'] ?? 0);
		$options = [];
		foreach ($menus as $menu => $title) {
			$options[$menu . ':0'] = '<' . $title . '>';
			LegacyMenu::parentOptions(
				LegacyMenu::buildTree($menu),
				$title,
				$menu,
				$exclude,
				$options,
			);
		}
		return $options;
	}
}

if (!function_exists('menu_get_menus')) {
	/**
	 * Returns the menus, as Drupal 7's menu_get_menus() did.
	 *
	 * Drupal 11 menu IDs are mapped to Drupal 7 names. Titles are translated and sorted.
	 *
	 * @param bool $all
	 *   Whether to include the menus Drupal 7 defined itself.
	 *
	 * @return array
	 *   Titles keyed by Drupal 7 menu name.
	 */
	function menu_get_menus($all = true)
	{
		$menus = [];
		foreach (\Drupal::entityTypeManager()->getStorage('menu')->loadMultiple() as $menu) {
			$name = LegacyMenu::d7Name($menu->id());
			if (!$all && array_key_exists($name, menu_list_system_menus())) {
				continue;
			}
			$menus[$name] = $menu->label();
		}
		asort($menus);
		return $menus;
	}
}

if (!function_exists('menu_load')) {
	/**
	 * Loads a menu, as Drupal 7's menu_load() did.
	 *
	 * @param string $menu_name
	 *   The Drupal 7 menu name.
	 *
	 * @return array|false
	 *   The menu with menu_name, title and description, or false.
	 */
	function menu_load($menu_name)
	{
		$menu = \Drupal::entityTypeManager()
			->getStorage('menu')
			->load(LegacyMenu::d11Name($menu_name));
		if ($menu === null) {
			return false;
		}
		return [
			'menu_name' => $menu_name,
			'title' => $menu->label(),
			'description' => $menu->getDescription(),
		];
	}
}

if (!function_exists('menu_save')) {
	/**
	 * Saves a custom menu as a Drupal 11 menu, as Drupal 7's menu_save() did.
	 *
	 * @param array $menu
	 *   The menu with menu_name, title and description.
	 */
	function menu_save($menu)
	{
		$storage = \Drupal::entityTypeManager()->getStorage('menu');
		$id = LegacyMenu::d11Name($menu['menu_name']);
		$entity = $storage->load($id);
		if ($entity === null) {
			$storage
				->create([
					'id' => $id,
					'label' => $menu['title'],
					'description' => $menu['description'],
				])
				->save();
		} else {
			$entity->set('label', $menu['title'])->set('description', $menu['description'])->save();
		}
		menu_cache_clear_all();
	}
}

if (!function_exists('menu_delete')) {
	/**
	 * Deletes a custom menu and its links, as Drupal 7's menu_delete() did.
	 *
	 * @param array $menu
	 *   The menu with menu_name.
	 */
	function menu_delete($menu)
	{
		LegacyMenu::deleteMenuLinks($menu['menu_name']);
		$storage = \Drupal::entityTypeManager()->getStorage('menu');
		$entity = $storage->load(LegacyMenu::d11Name($menu['menu_name']));
		$entity?->delete();
		menu_cache_clear_all();
	}
}

if (!function_exists('menu_node_prepare')) {
	/**
	 * Prepares the menu settings of a node for its edit form, as Drupal 7's menu_node_prepare() did.
	 *
	 * @param object $node
	 *   The node, changed in place so that $node->menu exists.
	 */
	function menu_node_prepare($node)
	{
		if (empty($node->menu)) {
			$menu_name = strtok(variable_get('menu_parent_' . $node->type, 'main-menu:0'), ':');
			$item = [];
			if (isset($node->nid)) {
				LegacyMenu::ensureTables();
				$mlid = false;
				$type_menus = variable_get('menu_options_' . $node->type, [
					'main-menu' => 'main-menu',
				]);
				if (in_array($menu_name, $type_menus)) {
					$mlid = db_query_range(
						"SELECT mlid FROM {menu_links} WHERE link_path = :path AND menu_name = :menu_name AND module = 'menu' ORDER BY mlid ASC",
						0,
						1,
						[':path' => 'node/' . $node->nid, ':menu_name' => $menu_name],
					)->fetchField();
				}
				if (!$mlid && !empty($type_menus)) {
					$mlid = db_query_range(
						"SELECT mlid FROM {menu_links} WHERE link_path = :path AND module = 'menu' AND menu_name IN (:type_menus) ORDER BY mlid ASC",
						0,
						1,
						[
							':path' => 'node/' . $node->nid,
							':type_menus' => array_values($type_menus),
						],
					)->fetchField();
				}
				if ($mlid) {
					$item = menu_link_load($mlid);
				}
			}
			$node->menu = $item + [
				'link_title' => '',
				'mlid' => 0,
				'plid' => 0,
				'menu_name' => $menu_name,
				'weight' => 0,
				'options' => [],
				'module' => 'menu',
				'expanded' => 0,
				'hidden' => 0,
				'has_children' => 0,
				'customized' => 0,
			];
		}
		if (!isset($node->menu['parent_depth_limit'])) {
			$node->menu['parent_depth_limit'] = _anachron_d7_menu_parent_depth_limit($node->menu);
		}
	}
}

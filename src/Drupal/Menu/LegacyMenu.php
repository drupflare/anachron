<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Menu;

use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupflare\Anachron\Drupal\Routing\HookMenuRegistry;
use Drupflare\Anachron\Php\PhaseTrace;
use function call_user_func_array;

/**
 * The Drupal 7 menu tables and their algorithms (includes/menu.inc), on Drupal 11.
 *
 * menu_links and menu_router keep their Drupal 7 columns so D7 code that queries them still works.
 * Each menu link also has a menu_link_content entity, with its uuid in the link's options.
 */
final class LegacyMenu
{
	public const MAX_PARTS = 12;

	public const MAX_DEPTH = 9;

	private const D11_NAMES = [
		'main-menu' => 'main',
		'user-menu' => 'account',
		'management' => 'admin',
		'navigation' => 'tools',
	];

	private const UUID_KEY = 'anachron_uuid';

	/** @var array<string, array|false> */
	private static array $items = [];

	public static function d11Name(string $name): string
	{
		return self::D11_NAMES[$name] ?? $name;
	}

	public static function d7Name(string $name): string
	{
		$names = array_flip(self::D11_NAMES);
		return $names[$name] ?? $name;
	}

	public static function ensureTables(): void
	{
		if (!db_table_exists('menu_custom')) {
			db_create_table('menu_custom', self::customSchema());
		}
		if (!db_table_exists('menu_router')) {
			db_create_table('menu_router', self::routerSchema());
		}
		if (!db_table_exists('menu_links')) {
			db_create_table('menu_links', self::linksSchema());
		}
	}

	private static function customSchema(): array
	{
		return [
			'fields' => [
				'menu_name' => [
					'type' => 'varchar',
					'length' => 32,
					'not null' => true,
					'default' => '',
				],
				'title' => [
					'type' => 'varchar',
					'length' => 255,
					'not null' => true,
					'default' => '',
				],
				'description' => ['type' => 'text', 'not null' => true],
			],
			'primary key' => ['menu_name'],
		];
	}

	private static function routerSchema(): array
	{
		$varchar = fn(int $length = 255) => [
			'type' => 'varchar',
			'length' => $length,
			'not null' => true,
			'default' => '',
		];
		$int = fn() => ['type' => 'int', 'not null' => true, 'default' => 0];
		return [
			'fields' => [
				'path' => $varchar(),
				'load_functions' => ['type' => 'blob', 'not null' => true],
				'to_arg_functions' => ['type' => 'blob', 'not null' => true],
				'access_callback' => $varchar(),
				'access_arguments' => ['type' => 'blob', 'not null' => false],
				'page_callback' => $varchar(),
				'page_arguments' => ['type' => 'blob', 'not null' => false],
				'delivery_callback' => $varchar(),
				'fit' => $int(),
				'number_parts' => [
					'type' => 'int',
					'size' => 'small',
					'not null' => true,
					'default' => 0,
				],
				'context' => $int(),
				'tab_parent' => $varchar(),
				'tab_root' => $varchar(),
				'title' => $varchar(),
				'title_callback' => $varchar(),
				'title_arguments' => $varchar(),
				'theme_callback' => $varchar(),
				'theme_arguments' => $varchar(),
				'type' => $int(),
				'description' => ['type' => 'text', 'not null' => true],
				'position' => $varchar(),
				'weight' => $int(),
				'include_file' => ['type' => 'text', 'size' => 'medium', 'not null' => false],
			],
			'primary key' => ['path'],
			'indexes' => [
				'fit' => ['fit'],
				'tab_parent' => [['tab_parent', 64], 'weight', 'title'],
				'tab_root_weight_title' => [['tab_root', 64], 'weight', 'title'],
			],
		];
	}

	private static function linksSchema(): array
	{
		$varchar = fn(int $length = 255) => [
			'type' => 'varchar',
			'length' => $length,
			'not null' => true,
			'default' => '',
		];
		$int = fn(bool $unsigned = false) => [
			'type' => 'int',
			'unsigned' => $unsigned,
			'not null' => true,
			'default' => 0,
		];
		$fields = [
			'menu_name' => $varchar(32),
			'mlid' => ['type' => 'serial', 'unsigned' => true, 'not null' => true],
			'plid' => $int(true),
			'link_path' => $varchar(),
			'router_path' => $varchar(),
			'link_title' => $varchar(),
			'options' => ['type' => 'blob', 'not null' => false],
			'module' => [
				'type' => 'varchar',
				'length' => 255,
				'not null' => true,
				'default' => 'system',
			],
			'hidden' => $int(),
			'external' => $int(),
			'has_children' => $int(),
			'expanded' => $int(),
			'weight' => $int(),
			'depth' => $int(),
			'customized' => $int(),
		];
		for ($i = 1; $i <= self::MAX_DEPTH; $i++) {
			$fields["p$i"] = $int(true);
		}
		$fields['updated'] = $int();
		return [
			'fields' => $fields,
			'primary key' => ['mlid'],
			'indexes' => [
				'path_menu' => [['link_path', 128], 'menu_name'],
				'menu_plid_expand_child' => ['menu_name', 'plid', 'expanded', 'has_children'],
				'router_path' => [['router_path', 128]],
			],
		];
	}

	/**
	 * Saves a menu link, as Drupal 7's menu_link_save() did.
	 *
	 * @param array $item
	 *   The link. Gets mlid, plid, depth, p1 to p9 and router_path filled in.
	 * @param array $existing
	 *   The stored row when the caller has it.
	 * @param array $candidates
	 *   Parent rows keyed by mlid.
	 *
	 * @return int|false
	 *   The mlid, or false when the link would be deeper than the maximum depth.
	 */
	public static function linkSave(
		array &$item,
		array $existing = [],
		array $candidates = [],
	): int|false {
		self::ensureTables();
		$item['external'] =
			self::isExternal($item['link_path']) || $item['link_path'] === '<front>' ? 1 : 0;
		$item += [
			'menu_name' => 'navigation',
			'weight' => 0,
			'link_title' => '',
			'hidden' => 0,
			'has_children' => 0,
			'expanded' => 0,
			'options' => [],
			'module' => 'menu',
			'customized' => 0,
			'updated' => 0,
		];
		if (isset($item['mlid'])) {
			if (!$existing) {
				$existing = self::rawRow((int) $item['mlid']) ?? [];
			}
			if ($existing) {
				$existing['options'] = unserialize($existing['options']);
			}
		} else {
			$existing = [];
		}

		$parent = self::findParent($item, $candidates);
		if (!empty($parent['mlid'])) {
			$item['plid'] = $parent['mlid'];
			$item['menu_name'] = $parent['menu_name'];
		} else {
			$item['plid'] = 0;
		}
		$menuName = $item['menu_name'];

		if (!$existing) {
			$item['mlid'] = db_insert('menu_links')
				->fields([
					'menu_name' => $item['menu_name'],
					'plid' => $item['plid'],
					'link_path' => $item['link_path'],
					'hidden' => $item['hidden'],
					'external' => $item['external'],
					'has_children' => $item['has_children'],
					'expanded' => $item['expanded'],
					'weight' => $item['weight'],
					'module' => $item['module'],
					'link_title' => $item['link_title'],
					'options' => serialize($item['options']),
					'customized' => $item['customized'],
					'updated' => $item['updated'],
				])
				->execute();
		}

		if ($item['plid'] == 0) {
			$item['p1'] = $item['mlid'];
			for ($i = 2; $i <= self::MAX_DEPTH; $i++) {
				$item["p$i"] = 0;
			}
			$item['depth'] = 1;
		} else {
			if ($item['has_children'] && $existing) {
				$limit = self::MAX_DEPTH - self::childrenRelativeDepth($existing) - 1;
			} else {
				$limit = self::MAX_DEPTH - 1;
			}
			if ($parent['depth'] > $limit) {
				if (!$existing) {
					db_delete('menu_links')->condition('mlid', $item['mlid'])->execute();
				}
				return false;
			}
			$item['depth'] = $parent['depth'] + 1;
			self::setParents($item, $parent);
		}

		if (
			$existing &&
			($item['plid'] != $existing['plid'] || $menuName != $existing['menu_name'])
		) {
			self::moveChildren($item, $existing);
		}

		if (
			empty($item['router_path']) ||
			!$existing ||
			$existing['link_path'] != $item['link_path']
		) {
			$item['router_path'] = $item['external']
				? ''
				: self::findRouterPath($item['link_path']);
		}

		self::syncContent($item);

		if (!$existing || array_intersect_key($item, $existing) != $existing) {
			db_update('menu_links')
				->fields([
					'menu_name' => $item['menu_name'],
					'plid' => $item['plid'],
					'link_path' => $item['link_path'],
					'router_path' => $item['router_path'],
					'hidden' => $item['hidden'],
					'external' => $item['external'],
					'has_children' => $item['has_children'],
					'expanded' => $item['expanded'],
					'weight' => $item['weight'],
					'depth' => $item['depth'],
					'p1' => $item['p1'],
					'p2' => $item['p2'],
					'p3' => $item['p3'],
					'p4' => $item['p4'],
					'p5' => $item['p5'],
					'p6' => $item['p6'],
					'p7' => $item['p7'],
					'p8' => $item['p8'],
					'p9' => $item['p9'],
					'module' => $item['module'],
					'link_title' => $item['link_title'],
					'options' => serialize($item['options']),
					'customized' => $item['customized'],
				])
				->condition('mlid', $item['mlid'])
				->execute();
			self::updateParentalStatus($item);
			self::menuCacheClear();
			self::invokeHook($existing ? 'menu_link_update' : 'menu_link_insert', $item);
		}
		return (int) $item['mlid'];
	}

	/**
	 * Loads a menu link row, as Drupal 7's menu_link_load() did.
	 *
	 * The row carries its router columns. Titles and hrefs are not translated.
	 *
	 * @return array|false
	 *   The link, or false.
	 */
	public static function linkLoad(int $mlid): array|false
	{
		self::ensureTables();
		$query = db_select('menu_links', 'ml')->fields('ml')->condition('ml.mlid', $mlid);
		$query->leftJoin('menu_router', 'm', 'm.path = ml.router_path');
		$query->addField('ml', 'weight', 'link_weight');
		$rows = self::fetch($query);
		if (!$rows) {
			return false;
		}
		$item = $rows[0];
		$item['weight'] = $item['link_weight'];
		$item['options'] = unserialize($item['options'] ?? '') ?: [];
		return $item;
	}

	/**
	 * Deletes menu links by mlid or by path, as Drupal 7's menu_link_delete() did.
	 */
	public static function linkDelete(?int $mlid, ?string $path = null): void
	{
		self::ensureTables();
		if ($mlid !== null) {
			$row = self::rawRow($mlid);
			if ($row) {
				self::deleteItem($row);
			}
			return;
		}
		foreach (
			self::fetch(
				db_select('menu_links')->fields('menu_links')->condition('link_path', $path),
			)
			as $link
		) {
			self::deleteItem($link);
		}
	}

	/**
	 * Deletes every link of a menu, as Drupal 7's menu_delete_links() did.
	 */
	public static function deleteMenuLinks(string $menuName): void
	{
		self::ensureTables();
		foreach (
			self::fetch(
				db_select('menu_links')->fields('menu_links')->condition('menu_name', $menuName),
			)
			as $link
		) {
			self::deleteItem($link, true);
		}
	}

	private static function deleteItem(array $item, bool $force = false): void
	{
		if ($item['module'] == 'system' && !$item['updated'] && !$force) {
			return;
		}
		if ($item['has_children']) {
			$children = self::fetch(
				db_select('menu_links')->fields('menu_links')->condition('plid', $item['mlid']),
			);
			foreach ($children as $child) {
				$loaded = self::linkLoad((int) $child['mlid']);
				if ($loaded) {
					$loaded['plid'] = $item['plid'];
					self::linkSave($loaded);
				}
			}
		}
		self::invokeHook('menu_link_delete', $item);
		self::deleteContent($item);
		db_delete('menu_links')->condition('mlid', $item['mlid'])->execute();
		self::updateParentalStatus($item);
		self::menuCacheClear();
	}

	/**
	 * Finds the parent of a link, as Drupal 7's _menu_link_find_parent() did.
	 *
	 * @return array|false
	 */
	public static function findParent(array $item, array $candidates = []): array|false
	{
		if (isset($item['plid']) && empty($item['plid'])) {
			return false;
		}
		$ids = [];
		if (isset($item['plid'])) {
			$ids[] = $item['plid'];
		}
		if (!empty($item['depth']) && $item['depth'] > 1) {
			for ($depth = $item['depth'] - 1; $depth >= 1; $depth--) {
				$ids[] = $item['p' . $depth];
			}
		}
		foreach ($ids as $mlid) {
			$parent = isset($candidates[$mlid]) ? $candidates[$mlid] : self::rawRow((int) $mlid);
			if ($parent) {
				return $parent;
			}
		}

		$parent = false;
		if (($item['module'] ?? '') === 'system') {
			$parentPath = $item['link_path'];
			do {
				$parent = false;
				$parentPath = substr($parentPath, 0, (int) strrpos($parentPath, '/'));
				$matches = self::fetch(
					db_select('menu_links')
						->fields('menu_links')
						->condition('module', 'system')
						->condition('menu_name', $item['menu_name'])
						->condition('link_path', $parentPath),
				);
				if (count($matches) === 1) {
					$parent = $matches[0];
				}
			} while ($parent === false && $parentPath);
		}
		return $parent;
	}

	/**
	 * Sets p1 to p9 for a link being saved, as Drupal 7's _menu_link_parents_set() did.
	 */
	public static function setParents(array &$item, array $parent): void
	{
		$i = 1;
		while ($i < $item['depth']) {
			$p = 'p' . $i++;
			$item[$p] = $parent[$p];
		}
		$p = 'p' . $i++;
		$item[$p] = $item['mlid'];
		while ($i <= self::MAX_DEPTH) {
			$p = 'p' . $i++;
			$item[$p] = 0;
		}
	}

	/**
	 * Updates has_children on the parent of a link, as Drupal 7 did.
	 */
	public static function updateParentalStatus(array $item, bool $exclude = false): void
	{
		if (!$item['plid']) {
			return;
		}
		$query = db_select('menu_links')
			->fields('menu_links', ['mlid'])
			->condition('menu_name', $item['menu_name'])
			->condition('hidden', 0)
			->condition('plid', $item['plid']);
		if ($exclude) {
			$query->condition('mlid', $item['mlid'], '<>');
		}
		$hasChildren = self::fetch($query) ? 1 : 0;
		db_update('menu_links')
			->fields(['has_children' => $hasChildren])
			->condition('mlid', $item['plid'])
			->execute();
	}

	/**
	 * Returns the depth below a link that its descendants reach, as Drupal 7 did.
	 */
	public static function childrenRelativeDepth(array $item): int
	{
		$query = db_select('menu_links')
			->fields('menu_links', ['depth'])
			->condition('menu_name', $item['menu_name']);
		for ($i = 1; $i <= self::MAX_DEPTH && $item["p$i"]; $i++) {
			$query->condition("p$i", $item["p$i"]);
		}
		$maxDepth = 0;
		foreach (self::fetch($query) as $row) {
			$maxDepth = max($maxDepth, (int) $row['depth']);
		}
		return $maxDepth > $item['depth'] ? $maxDepth - $item['depth'] : 0;
	}

	/**
	 * Moves the descendants of a link to its new place, as Drupal 7 did.
	 */
	private static function moveChildren(array $item, array $existing): void
	{
		$query = db_select('menu_links')
			->fields('menu_links')
			->condition('menu_name', $existing['menu_name']);
		for ($i = 1; $i <= self::MAX_DEPTH && $existing["p$i"]; $i++) {
			$query->condition("p$i", $existing["p$i"]);
		}
		$shift = $item['depth'] - $existing['depth'];
		foreach (self::fetch($query) as $row) {
			$fields = [
				'menu_name' => $item['menu_name'],
				'depth' => $row['depth'] + $shift,
			];
			for ($i = 1; $i <= self::MAX_DEPTH; $i++) {
				if ($i <= $item['depth']) {
					$fields["p$i"] = $item["p$i"];
					continue;
				}
				$source = $i - $shift;
				$fields["p$i"] = $source >= 1 && $source <= self::MAX_DEPTH ? $row["p$source"] : 0;
			}
			db_update('menu_links')->fields($fields)->condition('mlid', $row['mlid'])->execute();
		}
		self::updateParentalStatus($existing, true);
	}

	/**
	 * Finds the router path that serves a link path, as Drupal 7's _menu_find_router_path() did.
	 */
	private static function findRouterPath(string $linkPath): string
	{
		$parts = array_slice(explode('/', $linkPath), 0, self::MAX_PARTS);
		$row = self::routerRowFor(self::getAncestors($parts));
		return $row['path'] ?? '';
	}

	private static function routerRowFor(array $ancestors): ?array
	{
		// no mask fits this path, and an empty IN () is a query error
		if ($ancestors === []) {
			return null;
		}
		$rows = self::fetch(
			db_select('menu_router')
				->fields('menu_router')
				->condition('path', $ancestors, 'IN')
				->orderBy('fit', 'DESC')
				->range(0, 1),
		);
		return $rows[0] ?? null;
	}

	/**
	 * Mirrors a link into a menu_link_content entity, and records its uuid in the link's options.
	 */
	private static function syncContent(array &$item): void
	{
		self::ensureContentModule();
		$uuid = $item['options'][self::UUID_KEY] ?? null;
		$entity = $uuid
			? \Drupal::service('entity.repository')->loadEntityByUuid('menu_link_content', $uuid)
			: null;

		$parent = '';
		if (!empty($item['plid'])) {
			$parentRow = self::rawRow((int) $item['plid']);
			$parentUuid = $parentRow
				? unserialize($parentRow['options'])[self::UUID_KEY] ?? null
				: null;
			$parent = $parentUuid ? 'menu_link_content:' . $parentUuid : '';
		}
		$values = [
			'menu_name' => self::d11Name($item['menu_name']),
			'link' => [
				'uri' => $item['external']
					? $item['link_path']
					: 'internal:/' . ltrim($item['link_path'], '/'),
			],
			'title' => $item['link_title'],
			'enabled' => $item['hidden'] == 0,
			'expanded' => (bool) $item['expanded'],
			'weight' => $item['weight'],
			'parent' => $parent,
		];
		if ($item['link_path'] === '<front>') {
			$values['link'] = ['uri' => 'internal:/'];
		}
		if ($entity === null) {
			$entity = MenuLinkContent::create($values);
		} else {
			foreach ($values as $field => $value) {
				$entity->set($field, $value);
			}
		}
		$entity->save();
		$item['options'][self::UUID_KEY] = $entity->uuid();
	}

	private static function deleteContent(array $item): void
	{
		$uuid = unserialize($item['options'] ?? '')[self::UUID_KEY] ?? null;
		if (!$uuid || !\Drupal::moduleHandler()->moduleExists('menu_link_content')) {
			return;
		}
		$entity = \Drupal::service('entity.repository')->loadEntityByUuid(
			'menu_link_content',
			$uuid,
		);
		$entity?->delete();
	}

	private static function ensureContentModule(): void
	{
		if (!\Drupal::moduleHandler()->moduleExists('menu_link_content')) {
			\Drupal::service('module_installer')->install(['menu_link_content']);
		}
	}

	/**
	 * Rebuilds the router from the hook_menu() registry, as Drupal 7's menu_rebuild() did.
	 *
	 * The navigation links that Drupal 7 derived from router items are not rebuilt.
	 */
	public static function rebuild(): void
	{
		PhaseTrace::around('menu_rebuild tables', self::ensureTables(...), true);
		$callbacks = [];
		// ponytail: hook_menu() runs again in the router builder below; share one run if it shows up
		$registry = PhaseTrace::around(
			'menu_rebuild registry',
			static function (): array {
				$hookMenu = \Drupal::service(HookMenuRegistry::class);
				$hookMenu->reset();
				return $hookMenu->get();
			},
			true,
		);
		foreach ($registry as $module => $definitions) {
			foreach ($definitions as $path => $definition) {
				$definition['module'] = $module;
				$callbacks[$path] = $definition;
			}
		}
		[$menu, $masks] = PhaseTrace::around(
			'menu_rebuild router build',
			static function () use (&$callbacks): array {
				return self::routerBuild($callbacks);
			},
			true,
		);
		PhaseTrace::around(
			'menu_rebuild router save',
			static fn() => self::routerSave($menu, $masks),
			true,
		);
		PhaseTrace::around(
			'menu_rebuild router builder',
			static fn() => \Drupal::service('router.builder')->rebuild(),
			true,
		);
		PhaseTrace::around('menu_rebuild cache clear', self::menuCacheClear(...), true);
	}

	/**
	 * Builds the router table from hook_menu() items, as Drupal 7's _menu_router_build() did.
	 *
	 * Each item moves out of $callbacks as it is built, so the caller's copy does not stay alive.
	 *
	 * @return array{0: array, 1: int[]}
	 *   The router items keyed by path, and the masks in descending fit order.
	 */
	public static function routerBuild(array &$callbacks): array
	{
		$menu = [];
		$masks = [];
		$sort = [];
		foreach (array_keys($callbacks) as $path) {
			$item = $callbacks[$path];
			unset($callbacks[$path]);
			$loadFunctions = [];
			$toArgFunctions = [];
			$fit = 0;
			$move = false;

			$parts = explode('/', $path, self::MAX_PARTS);
			$numberParts = count($parts);
			$slashes = $numberParts - 1;
			foreach ($parts as $k => $part) {
				$match = false;
				if (preg_match('/^%([a-z_][a-z0-9_]*|)$/i', $part, $matches)) {
					if (empty($matches[1])) {
						$match = true;
						$loadFunctions[$k] = null;
					} else {
						if (function_exists($matches[1] . '_to_arg')) {
							$toArgFunctions[$k] = $matches[1] . '_to_arg';
							$loadFunctions[$k] = null;
							$match = true;
						}
						if (function_exists($matches[1] . '_load')) {
							$function = $matches[1] . '_load';
							$loadFunctions[$k] = isset($item['load arguments'])
								? [$function => $item['load arguments']]
								: $function;
							$match = true;
						}
					}
				}
				if ($match) {
					$parts[$k] = '%';
				} else {
					$fit |= 1 << ($slashes - $k);
				}
			}
			if ($fit) {
				$move = true;
			} else {
				$fit = (1 << $numberParts) - 1;
			}
			$masks[$fit] = 1;
			$item['_load_functions'] = $loadFunctions;
			$item['to_arg_functions'] = empty($toArgFunctions) ? '' : serialize($toArgFunctions);
			$item += [
				'title' => '',
				'weight' => 0,
				'type' => MENU_NORMAL_ITEM,
				'module' => '',
				'_number_parts' => $numberParts,
				'_parts' => $parts,
				'_fit' => $fit,
			];
			$item += [
				'_visible' => (bool) ($item['type'] & MENU_VISIBLE_IN_BREADCRUMB),
				'_tab' => (bool) ($item['type'] & MENU_IS_LOCAL_TASK),
			];
			$newPath = $move ? implode('/', $item['_parts']) : $path;
			$menu[$newPath] = $item;
			$sort[$newPath] = $numberParts;
		}
		array_multisort($sort, SORT_NUMERIC, $menu);

		foreach (array_keys($menu) as $path) {
			$item = &$menu[$path];
			if (!$item['_tab']) {
				$item['tab_parent'] = '';
				$item['tab_root'] = $path;
			} elseif (!isset($item['context'])) {
				$item['context'] = 0;
			}
			for ($i = $item['_number_parts'] - 1; $i; $i--) {
				$parentPath = implode('/', array_slice($item['_parts'], 0, $i));
				if (!isset($menu[$parentPath])) {
					continue;
				}
				$parent = &$menu[$parentPath];
				if (!isset($item['menu_name'])) {
					if (!isset($parent['menu_name'])) {
						$menuName = self::fetch(
							db_select('menu_links')
								->fields('menu_links', ['menu_name'])
								->condition('router_path', $parentPath)
								->condition('module', 'system'),
						);
						if ($menuName) {
							$parent['menu_name'] = $menuName[0]['menu_name'];
						}
					}
					if (!empty($parent['menu_name'])) {
						$item['menu_name'] = $parent['menu_name'];
					}
				}
				if (!isset($item['tab_parent'])) {
					$item['tab_parent'] = $parentPath;
				}
				if (!isset($item['tab_root']) && !$parent['_tab']) {
					$item['tab_root'] = $parentPath;
				}
				if (
					$item['type'] == MENU_DEFAULT_LOCAL_TASK &&
					!isset($item['access callback']) &&
					isset($parent['access callback'])
				) {
					$item['access callback'] = $parent['access callback'];
					if (!isset($item['access arguments']) && isset($parent['access arguments'])) {
						$item['access arguments'] = $parent['access arguments'];
					}
				}
				if (!isset($item['page callback']) && isset($parent['page callback'])) {
					$item['page callback'] = $parent['page callback'];
					if (!isset($item['page arguments']) && isset($parent['page arguments'])) {
						$item['page arguments'] = $parent['page arguments'];
					}
					if (!isset($item['file path']) && isset($parent['file path'])) {
						$item['file path'] = $parent['file path'];
					}
					if (!isset($item['file']) && isset($parent['file'])) {
						$item['file'] = $parent['file'];
						if (
							empty($item['file path']) &&
							isset($item['module']) &&
							isset($parent['module']) &&
							$item['module'] != $parent['module']
						) {
							$item['file path'] = drupal_get_path('module', $parent['module']);
						}
					}
				}
				if (!isset($item['delivery callback']) && isset($parent['delivery callback'])) {
					$item['delivery callback'] = $parent['delivery callback'];
				}
				if (!isset($item['theme callback']) && isset($parent['theme callback'])) {
					$item['theme callback'] = $parent['theme callback'];
					if (!isset($item['theme arguments']) && isset($parent['theme arguments'])) {
						$item['theme arguments'] = $parent['theme arguments'];
					}
				}
				if (!isset($item['load arguments'])) {
					foreach ($item['_load_functions'] as $k => $function) {
						if (
							!is_array($function) &&
							isset($parent['_load_functions'][$k]) &&
							is_array($parent['_load_functions'][$k]) &&
							key($parent['_load_functions'][$k]) === $function
						) {
							$item['_load_functions'][$k] = $parent['_load_functions'][$k];
						}
					}
				}
				unset($parent);
			}
			if (!isset($item['access callback']) && isset($item['access arguments'])) {
				$item['access callback'] = 'user_access';
			}
			if (!isset($item['access callback']) || empty($item['page callback'])) {
				$item['access callback'] = 0;
			}
			if (is_bool($item['access callback'])) {
				$item['access callback'] = (int) $item['access callback'];
			}
			$item['load_functions'] = empty($item['_load_functions'])
				? ''
				: serialize($item['_load_functions']);
			$item += [
				'access arguments' => [],
				'access callback' => '',
				'page arguments' => [],
				'page callback' => '',
				'delivery callback' => '',
				'title arguments' => [],
				'title callback' => 't',
				'theme arguments' => [],
				'theme callback' => '',
				'description' => '',
				'position' => '',
				'context' => 0,
				'tab_parent' => '',
				'tab_root' => $path,
				'path' => $path,
				'file' => '',
				'file path' => '',
				'include file' => '',
			];
			if ($item['file']) {
				$filePath = $item['file path'] ?: drupal_get_path('module', $item['module']);
				$item['include file'] = $filePath . '/' . $item['file'];
			}
			unset($item);
		}

		$masks = array_keys($masks);
		rsort($masks);
		return [$menu, $masks];
	}

	/**
	 * Replaces the router table, as Drupal 7's _menu_router_save() did.
	 */
	public static function routerSave(array $menu, array $masks): void
	{
		self::ensureTables();
		db_truncate('menu_router')->execute();
		foreach ($menu as $item) {
			db_insert('menu_router')
				->fields([
					'path' => $item['path'],
					'load_functions' => $item['load_functions'],
					'to_arg_functions' => $item['to_arg_functions'],
					'access_callback' => $item['access callback'],
					'access_arguments' => serialize($item['access arguments']),
					'page_callback' => $item['page callback'],
					'page_arguments' => serialize($item['page arguments']),
					'delivery_callback' => $item['delivery callback'],
					'fit' => $item['_fit'],
					'number_parts' => $item['_number_parts'],
					'context' => $item['context'],
					'tab_parent' => $item['tab_parent'],
					'tab_root' => $item['tab_root'],
					'title' => $item['title'],
					'title_callback' => $item['title callback'],
					'title_arguments' => $item['title arguments']
						? serialize($item['title arguments'])
						: '',
					'theme_callback' => $item['theme callback'],
					'theme_arguments' => serialize($item['theme arguments']),
					'type' => $item['type'],
					'description' => $item['description'],
					'position' => $item['position'],
					'weight' => $item['weight'],
					'include_file' => $item['include file'],
				])
				->execute();
		}
		variable_set('menu_masks', $masks);
	}

	/**
	 * Returns the router paths that could match a path, as Drupal 7's menu_get_ancestors() did.
	 *
	 * @param string[] $parts
	 *
	 * @return string[]
	 */
	public static function getAncestors(array $parts): array
	{
		$numberParts = count($parts);
		$ancestors = [];
		$length = $numberParts - 1;
		$end = (1 << $numberParts) - 1;
		$masks = variable_get('menu_masks');
		if (!$masks) {
			$masks = range(511, 1);
		}
		foreach ($masks as $i) {
			if ($i > $end) {
				continue;
			} elseif ($i < 1 << $length) {
				--$length;
			}
			$current = '';
			for ($j = $length; $j >= 0; $j--) {
				$current .= $i & (1 << $j) ? $parts[$length - $j] : '%';
				if ($j) {
					$current .= '/';
				}
			}
			$ancestors[] = $current;
		}
		return $ancestors;
	}

	/**
	 * Unserializes router data and replaces integer entries with path arguments, as Drupal 7 did.
	 */
	public static function unserializeArguments(?string $data, array $map): array
	{
		$values = unserialize((string) $data);
		if (!$values) {
			return [];
		}
		foreach ($values as $key => $value) {
			if (is_int($value)) {
				$values[$key] = $map[$value] ?? null;
			}
		}
		return $values;
	}

	/**
	 * Returns the router item for a path, as Drupal 7's menu_get_item() did.
	 *
	 * @return array|false
	 */
	public static function getItem(?string $path = null, ?array $routerItem = null): array|false
	{
		if ($path === null) {
			$path = trim(\Drupal::service('path.current')->getPath(), '/');
		}
		if ($routerItem !== null) {
			self::$items[$path] = $routerItem;
		}
		if (array_key_exists($path, self::$items)) {
			return self::$items[$path];
		}
		self::ensureTables();
		if (!variable_get('menu_masks')) {
			self::rebuild();
		}
		$originalMap = explode('/', $path);
		$parts = array_slice($originalMap, 0, self::MAX_PARTS);
		$routerItem = self::routerRowFor(self::getAncestors($parts)) ?? null;
		if ($routerItem) {
			drupal_alter('menu_get_item', $routerItem, $path, $originalMap);
			$map = self::translate($routerItem, $originalMap);
			$routerItem['original_map'] = $originalMap;
			if ($map === false) {
				self::$items[$path] = false;
				return false;
			}
			if ($routerItem['access']) {
				$routerItem['map'] = $map;
				$routerItem['page_arguments'] = array_merge(
					self::unserializeArguments($routerItem['page_arguments'], $map),
					array_slice($map, (int) $routerItem['number_parts']),
				);
				$routerItem['theme_arguments'] = array_merge(
					self::unserializeArguments($routerItem['theme_arguments'], $map),
					array_slice($map, (int) $routerItem['number_parts']),
				);
			}
		}
		self::$items[$path] = $routerItem ?? self::currentRouteItem($path, $originalMap);
		return self::$items[$path];
	}

	/**
	 * Describes the matched Drupal 11 route of the current page as a router item.
	 *
	 * Drupal 7 had a router item for every page that loaded, and code such as
	 * `menu_get_item()['page_callback']` reads one. A route that no `hook_menu()` defined has no
	 * row, so the item holds the path and an empty callback.
	 *
	 * @param string $path
	 *   The path asked for.
	 * @param array<int, string> $map
	 *   The path split into its parts.
	 *
	 * @return array|false
	 *   The item, or false when the path is not the current page or no route matched.
	 */
	private static function currentRouteItem(string $path, array $map): array|false
	{
		$current = trim(\Drupal::service('path.current')->getPath(), '/');
		if ($path !== $current || \Drupal::routeMatch()->getRouteObject() === null) {
			return false;
		}
		return [
			'path' => $path,
			'href' => $path,
			'load_functions' => [],
			'to_arg_functions' => '',
			'access_callback' => '',
			'access_arguments' => [],
			'access' => true,
			'page_callback' => '',
			'page_arguments' => [],
			'delivery_callback' => '',
			'fit' => 0,
			'number_parts' => count($map),
			'context' => 0,
			'tab_parent' => '',
			'tab_root' => $path,
			'tab_root_href' => $path,
			'title' => '',
			'title_callback' => '',
			'title_arguments' => '',
			'theme_callback' => '',
			'theme_arguments' => [],
			'type' => 0,
			'description' => '',
			'position' => '',
			'weight' => 0,
			'include_file' => '',
			'map' => $map,
			'original_map' => $map,
		];
	}

	/**
	 * Clears the static router item cache.
	 */
	public static function resetItems(): void
	{
		self::$items = [];
	}

	/**
	 * Loads the objects of a router item and checks its access, as Drupal 7 did.
	 *
	 * The title is not passed through the title callback here, so titles stay as stored.
	 *
	 * @return array|false
	 *   The path map with loaded objects, or false when a load function returns false.
	 */
	public static function translate(array &$routerItem, array $map): array|false
	{
		$pathMap = $map;
		if (!empty($routerItem['load_functions']) && !self::loadObjects($routerItem, $map)) {
			$routerItem['access'] = false;
			return false;
		}
		$linkMap = explode('/', $routerItem['path']);
		$tabRootMap = explode('/', (string) ($routerItem['tab_root'] ?? ''));
		$tabParentMap = explode('/', (string) ($routerItem['tab_parent'] ?? ''));
		for ($i = 0; $i < $routerItem['number_parts']; $i++) {
			if (($linkMap[$i] ?? null) === '%') {
				$linkMap[$i] = $pathMap[$i] ?? null;
			}
			if (($tabRootMap[$i] ?? null) === '%') {
				$tabRootMap[$i] = $pathMap[$i] ?? null;
			}
			if (($tabParentMap[$i] ?? null) === '%') {
				$tabParentMap[$i] = $pathMap[$i] ?? null;
			}
		}
		$routerItem['href'] = implode('/', $linkMap);
		$routerItem['tab_root_href'] = implode('/', $tabRootMap);
		$routerItem['tab_parent_href'] = implode('/', $tabParentMap);
		$routerItem['options'] = [];
		self::checkAccess($routerItem, $map);
		return $map;
	}

	/**
	 * Runs the load functions of a router item, as Drupal 7's _menu_load_objects() did.
	 */
	public static function loadObjects(array &$item, array &$map): bool
	{
		$loadFunctions = $item['load_functions'];
		if (!is_array($loadFunctions)) {
			$loadFunctions = unserialize($loadFunctions);
		}
		$pathMap = $map;
		foreach ($loadFunctions as $index => $function) {
			if (!$function) {
				continue;
			}
			$value = $pathMap[$index] ?? '';
			if (is_array($function)) {
				$args = current($function);
				$function = key($function);
				$loadFunctions[$index] = $function;
				foreach ($args as $i => $arg) {
					if ($arg === '%index') {
						$args[$i] = $index;
					}
					if ($arg === '%map') {
						$args[$i] = &$map;
					}
					if (is_int($arg)) {
						$args[$i] = $pathMap[$arg] ?? '';
					}
				}
				array_unshift($args, $value);
				$return = call_user_func_array($function, $args);
			} else {
				$return = $function($value);
			}
			if ($return === false) {
				$item['access'] = false;
				return false;
			}
			$map[$index] = $return;
		}
		$item['load_functions'] = $loadFunctions;
		return true;
	}

	/**
	 * Sets $item['access'] from the access callback, as Drupal 7's _menu_check_access() did.
	 */
	public static function checkAccess(array &$item, array $map): void
	{
		$item['access'] = false;
		$callback = empty($item['access_callback']) ? 0 : trim((string) $item['access_callback']);
		if (is_numeric($callback)) {
			$item['access'] = (bool) $callback;
			return;
		}
		$arguments = self::unserializeArguments($item['access_arguments'] ?? '', $map);
		if ($callback === 'user_access') {
			$item['access'] =
				count($arguments) === 1
					? user_access($arguments[0])
					: user_access($arguments[0], $arguments[1]);
		} elseif (function_exists($callback)) {
			$item['access'] = call_user_func_array($callback, $arguments);
		}
	}

	/**
	 * Builds a menu tree from menu_links rows, as Drupal 7's _menu_build_tree() did.
	 *
	 * Items the current user cannot access are dropped with their subtrees. Node access on
	 * node links is not checked.
	 *
	 * @return array
	 *   The tree, keyed by mlid, each entry with 'link' and 'below'.
	 */
	public static function buildTree(string $menuName, array $parameters = []): array
	{
		self::ensureTables();
		$query = db_select('menu_links', 'ml')->fields('ml');
		$query->leftJoin('menu_router', 'm', 'm.path = ml.router_path');
		$query->fields('m', [
			'load_functions',
			'to_arg_functions',
			'access_callback',
			'access_arguments',
			'page_callback',
			'page_arguments',
			'delivery_callback',
			'tab_parent',
			'tab_root',
			'title',
			'title_callback',
			'title_arguments',
			'theme_callback',
			'theme_arguments',
			'type',
			'description',
		]);
		for ($i = 1; $i <= self::MAX_DEPTH; $i++) {
			$query->orderBy("ml.p$i", 'ASC');
		}
		$query->condition('ml.menu_name', $menuName);
		if (!empty($parameters['expanded'])) {
			$query->condition('ml.plid', $parameters['expanded'], 'IN');
		} elseif (!empty($parameters['only_active_trail'])) {
			$query->condition('ml.mlid', $parameters['active_trail'], 'IN');
		}
		$minDepth = $parameters['min_depth'] ?? 1;
		if ($minDepth != 1) {
			$query->condition('ml.depth', $minDepth, '>=');
		}
		if (isset($parameters['max_depth'])) {
			$query->condition('ml.depth', $parameters['max_depth'], '<=');
		}
		foreach ($parameters['conditions'] ?? [] as $column => $value) {
			$query->condition($column, $value);
		}
		$links = self::fetch($query);
		$activeTrail = $parameters['active_trail'] ?? [];
		$tree = self::treeData($links, $activeTrail, $minDepth);
		self::checkTreeAccess($tree);
		return $tree;
	}

	/**
	 * Nests rows ordered by materialized path, as Drupal 7's menu_tree_data() did.
	 */
	public static function treeData(array $links, array $parents = [], int $depth = 1): array
	{
		$queue = array_reverse($links);
		return self::treeDataFrom($queue, $parents, $depth);
	}

	private static function treeDataFrom(array &$links, array $parents, int $depth): array
	{
		$tree = [];
		while ($item = array_pop($links)) {
			$item['in_active_trail'] = in_array($item['mlid'], $parents);
			$tree[$item['mlid']] = ['link' => $item, 'below' => []];
			$next = end($links);
			if ($next && $next['depth'] > $depth) {
				$tree[$item['mlid']]['below'] = self::treeDataFrom(
					$links,
					$parents,
					$next['depth'],
				);
				$next = end($links);
			}
			if (!$next || $next['depth'] < $depth) {
				break;
			}
		}
		return $tree;
	}

	private static function checkTreeAccess(array &$tree): void
	{
		foreach ($tree as $mlid => &$branch) {
			$link = &$branch['link'];
			if ($link['external'] || $link['router_path'] === '' || $link['router_path'] === null) {
				$link['access'] = true;
			} else {
				self::checkAccess($link, explode('/', $link['link_path']));
			}
			self::checkTreeAccess($branch['below']);
			if (!$link['access']) {
				unset($tree[$mlid]);
			}
			unset($link);
		}
		unset($branch);
	}

	/**
	 * Removes the menu cache. Drupal 11 menu plugins and the cache.menu bin hold the menu data.
	 */
	/**
	 * Adds the parent choices of a tree, skipping the excluded link and its children.
	 *
	 * @param array $options
	 *   Labels keyed by 'menu_name:mlid', filled in place.
	 */
	public static function parentOptions(
		array $tree,
		string $title,
		string $menu,
		int $exclude,
		array &$options,
		int $depth = 0,
	): void {
		foreach ($tree as $branch) {
			$link = $branch['link'];
			if ((int) $link['mlid'] === $exclude) {
				continue;
			}
			$options[$menu . ':' . $link['mlid']] =
				'<' . $title . '>' . str_repeat('-', $depth) . ' ' . $link['link_title'];
			self::parentOptions($branch['below'], $title, $menu, $exclude, $options, $depth + 1);
		}
	}

	/**
	 * Calls each module's implementation of a hook with one argument.
	 *
	 * module_invoke_all() takes no arguments, so the modules are called here.
	 */
	private static function invokeHook(string $hook, array $item): void
	{
		foreach (module_implements($hook) as $module) {
			$function = $module . '_' . $hook;
			$function($item);
		}
	}

	public static function menuCacheClear(): void
	{
		foreach (
			[
				'plugin.manager.menu.link',
				'plugin.manager.menu.local_task',
				'plugin.manager.menu.local_action',
				'plugin.manager.menu.contextual_link',
			]
			as $service
		) {
			if (!\Drupal::hasService($service)) {
				continue;
			}
			$manager = \Drupal::service($service);
			// the menu link manager has resetDefinitions() and no cached discovery to clear
			if (method_exists($manager, 'clearCachedDefinitions')) {
				$manager->clearCachedDefinitions();
			} elseif (method_exists($manager, 'resetDefinitions')) {
				$manager->resetDefinitions();
			}
		}
		if (\Drupal::hasService('cache.menu')) {
			\Drupal::service('cache.menu')->deleteAll();
		}
	}

	private static function isExternal(string $path): bool
	{
		return (bool) preg_match('!^[a-z][a-z0-9+.\-]*:!i', $path);
	}

	/**
	 * Loads menu_links rows as arrays.
	 */
	public static function fetch(object $query): array
	{
		$rows = [];
		foreach ($query->execute() as $row) {
			$rows[] = (array) $row;
		}
		return $rows;
	}

	private static function rawRow(int $mlid): ?array
	{
		self::ensureTables();
		$rows = self::fetch(
			db_select('menu_links')->fields('menu_links')->condition('mlid', $mlid),
		);
		return $rows[0] ?? null;
	}
}

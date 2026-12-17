<?php

/**
 * @file
 * Drupal 7 functions the i18n module calls, from the core files and modules they came from.
 */

declare(strict_types=1);

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Url;
use Drupal\language\LanguageSwitcherInterface;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupflare\Anachron\Drupal\Menu\LegacyMenu;
use Drupflare\Anachron\Php\CompatibilityRecord;

if (!function_exists('menu_load_all')) {
	/**
	 * Returns the custom menus, as Drupal 7's menu_load_all() did.
	 *
	 * @return array
	 *   Rows keyed by Drupal 7 menu name, each with menu_name, title and description.
	 */
	function menu_load_all()
	{
		$menus = [];
		foreach (Drupal::entityTypeManager()->getStorage('menu')->loadMultiple() as $menu) {
			$name = LegacyMenu::d7Name($menu->id());
			$menus[$name] = [
				'menu_name' => $name,
				'title' => $menu->label(),
				'description' => $menu->getDescription(),
			];
		}
		return $menus;
	}
}

if (!function_exists('_menu_parent_depth_limit')) {
	/**
	 * Returns the deepest level an item's parents can sit at, as Drupal 7 did.
	 *
	 * @param array $item
	 *   The menu item, with mlid and has_children.
	 *
	 * @return int
	 *   The deepest level for a parent.
	 */
	function _menu_parent_depth_limit($item)
	{
		$children =
			$item['mlid'] && $item['has_children'] ? LegacyMenu::childrenRelativeDepth($item) : 0;
		return MENU_MAX_DEPTH - 1 - $children;
	}
}

if (!function_exists('_menu_parents_recurse')) {
	/**
	 * Adds the menu links below a tree to the parent choices, as Drupal 7's _menu_parents_recurse() did.
	 *
	 * @param array $tree
	 *   Tree nodes, each with a link and its children in below.
	 * @param string $menu_name
	 *   The Drupal 7 menu name.
	 * @param string $indent
	 *   The prefix for the titles at this level.
	 * @param array $options
	 *   The choices, changed in place and keyed by 'menu_name:mlid'.
	 * @param int $exclude
	 *   The mlid to leave out, with its children left in place.
	 * @param int $depth_limit
	 *   The deepest level to list.
	 */
	function _menu_parents_recurse($tree, $menu_name, $indent, &$options, $exclude, $depth_limit)
	{
		foreach ($tree as $data) {
			$link = $data['link'];
			if ($link['depth'] > $depth_limit) {
				break;
			}
			if ($link['mlid'] == $exclude || $link['hidden'] < 0) {
				continue;
			}
			$title = $indent . ' ' . truncate_utf8($link['link_title'], 30, true, false);
			if ($link['hidden']) {
				$title .= ' (' . t('disabled') . ')';
			} elseif (!empty($link['node_unpublished'])) {
				$title .= ' (' . t('unpublished') . ')';
			} elseif ($link['link_path'] == 'user' && $link['module'] == 'system') {
				$title .= ' (' . t('logged in users only') . ')';
			}
			$options[$menu_name . ':' . $link['mlid']] = $title;
			if ($data['below']) {
				_menu_parents_recurse(
					$data['below'],
					$menu_name,
					$indent . '--',
					$options,
					$exclude,
					$depth_limit,
				);
			}
		}
	}
}

if (!function_exists('menu_edit_item_validate')) {
	/**
	 * Validates a menu link's path, as Drupal 7's menu_edit_item_validate() did.
	 *
	 * The path is reduced to a system path, and its query and fragment move into the link options.
	 * A path that is empty or not valid is an error on link_path.
	 *
	 * @param array $form
	 *   The form.
	 * @param array $form_state
	 *   The form state. Its values are changed in place.
	 */
	function menu_edit_item_validate($form, &$form_state)
	{
		$item = anachron_d7_form_state_get($form_state, ['values']) ?? [];
		$normal_path = drupal_get_normal_path($item['link_path']);
		if ($item['link_path'] != $normal_path) {
			drupal_set_message(
				t(
					'The menu system stores system paths only, but will use the URL alias for display. %link_path has been stored as %normal_path',
					['%link_path' => $item['link_path'], '%normal_path' => $normal_path],
				),
			);
			$item['link_path'] = $normal_path;
		}
		if (!url_is_external($item['link_path'])) {
			$parsed_link = parse_url($item['link_path']);
			if (isset($parsed_link['query'])) {
				$item['options']['query'] = drupal_get_query_array($parsed_link['query']);
			} else {
				unset($item['options']['query']);
			}
			if (isset($parsed_link['fragment'])) {
				$item['options']['fragment'] = $parsed_link['fragment'];
			} else {
				unset($item['options']['fragment']);
			}
			if (isset($parsed_link['path']) && $item['link_path'] != $parsed_link['path']) {
				$item['link_path'] = $parsed_link['path'];
			}
		}
		if (!trim($item['link_path']) || !drupal_valid_path($item['link_path'], true)) {
			form_set_error(
				'link_path',
				t("The path '@link_path' is either invalid or you do not have access to it.", [
					'@link_path' => $item['link_path'],
				]),
			);
		}
		anachron_d7_form_state_set($form_state, ['values'], $item);
	}
}

if (!function_exists('forum_forum_load')) {
	/**
	 * Returns the forum tree, as Drupal 7's forum_forum_load() did.
	 *
	 * The forum module is not part of the Drupal 11 core this repository pins, so a site without
	 * it has no forums and the answer is false. A site with it gets false too, and the refusal is
	 * recorded, because the tree is not read.
	 *
	 * @param int|null $tid
	 *   The forum term ID, or null for the top level.
	 *
	 * @return false
	 *   Always false.
	 */
	function forum_forum_load($tid = null)
	{
		if (!Drupal::moduleHandler()->moduleExists('forum')) {
			return false;
		}
		CompatibilityRecord::note(
			'forum_forum_load()',
			CompatibilityRecord::REFUSED,
			'the forum tree is not read; the answer is false',
		);
		return false;
	}
}

if (!function_exists('_forum_node_check_node_type')) {
	/**
	 * Tells whether a node type can be put in a forum, as Drupal 7's _forum_node_check_node_type() did.
	 *
	 * @param object $node
	 *   A node object.
	 *
	 * @return bool
	 *   Whether the node type has a forum field.
	 */
	function _forum_node_check_node_type($node)
	{
		return field_info_instance('node', 'taxonomy_forums', $node->type) !== null;
	}
}

if (!function_exists('language_negotiation_get_switch_links')) {
	/**
	 * Returns the switch links of the first provider that gives any, as Drupal 7's version did.
	 *
	 * @param string $type
	 *   The Drupal 7 language type name.
	 * @param string $path
	 *   The internal path the links point at.
	 *
	 * @return object|false
	 *   An object with links and the provider ID, or false when no provider gives links.
	 */
	function language_negotiation_get_switch_links($type, $path)
	{
		$name = _anachron_d7_language_type($type);
		$negotiator = Drupal::service('language_negotiator');
		$url = Url::fromUri('internal:/' . ltrim((string) $path, '/'));
		foreach ($negotiator->getNegotiationMethods($name) as $method_id => $method) {
			$switcher = $negotiator->getNegotiationMethodInstance($method_id);
			if (!($switcher instanceof LanguageSwitcherInterface)) {
				continue;
			}
			$result = $switcher->getLanguageSwitchLinks(Drupal::request(), $name, $url);
			if (empty($result)) {
				continue;
			}
			foreach ($result as $langcode => $link) {
				$result[$langcode]['attributes']['xml:lang'] = $langcode;
			}
			Drupal::moduleHandler()->alter('language_switch_links', $result, $type, $path);
			$provider = $method_id;
			foreach (
				[
					'locale-url',
					'locale-session',
					'locale-user',
					'locale-browser',
					'language-default',
				]
				as $d7_id
			) {
				if (_anachron_d7_language_method($d7_id) === $method_id) {
					$provider = $d7_id;
				}
			}
			return (object) ['links' => $result, 'provider' => $provider];
		}
		return false;
	}
}

if (!function_exists('locale_translate_edit_form_validate')) {
	/**
	 * Checks the translations of a string edit for disallowed HTML, as Drupal 7's version did.
	 *
	 * A missing text group gets the check, so an unchecked string is never accepted by default.
	 *
	 * @param array $form
	 *   The form.
	 * @param array $form_state
	 *   The form state, with the values.
	 */
	function locale_translate_edit_form_validate($form, &$form_state)
	{
		$textgroup = anachron_d7_form_state_get($form_state, ['values', 'textgroup']) ?? 'default';
		$safe_check_needed = $textgroup == 'default';
		foreach (
			anachron_d7_form_state_get($form_state, ['values', 'translations']) ?? []
			as $value
		) {
			if ($safe_check_needed && !locale_string_is_safe($value)) {
				form_set_error(
					'translations',
					t('The submitted string contains disallowed HTML: %string', [
						'%string' => $value,
					]),
				);
				watchdog(
					'locale',
					'Attempted submission of a translation string with disallowed HTML: %string',
					['%string' => $value],
					WATCHDOG_WARNING,
				);
			}
		}
	}
}

if (!function_exists('locale_translate_edit_form_submit')) {
	/**
	 * Saves the translations of one string from the edit form, as Drupal 7's version did.
	 *
	 * An empty translation removes the stored one. The form redirects to the translate overview.
	 *
	 * @param array $form
	 *   The form.
	 * @param array $form_state
	 *   The form state, with the values. Its redirect is set.
	 */
	function locale_translate_edit_form_submit($form, &$form_state)
	{
		$lid = anachron_d7_form_state_get($form_state, ['values', 'lid']);
		$storage = Drupal::service('locale.storage');
		foreach (
			anachron_d7_form_state_get($form_state, ['values', 'translations']) ?? []
			as $key => $value
		) {
			$translation = $storage->findTranslation(['lid' => $lid, 'language' => $key]);
			if (!empty($value)) {
				if ($translation) {
					$translation->setString($value)->save();
				} else {
					$storage
						->createTranslation([
							'lid' => $lid,
							'language' => $key,
							'translation' => $value,
						])
						->save();
				}
			} elseif ($translation && !empty($translation->getString())) {
				$storage->deleteTranslations(['lid' => $lid, 'language' => $key]);
			}
			_locale_invalidate_js($key);
		}

		drupal_set_message(t('The string has been saved.'));

		_locale_invalidate_js();
		cache_clear_all('locale:', 'cache', true);

		anachron_d7_form_state_set(
			$form_state,
			['redirect'],
			'admin/config/regional/translate/translate',
		);
	}
}

if (!function_exists('_locale_translate_seek_query')) {
	/**
	 * Returns the string search filters kept in the session, as Drupal 7's version did.
	 *
	 * @return array
	 *   The filters that are set, keyed by string, language, translation and group.
	 */
	function _locale_translate_seek_query()
	{
		$query = [];
		foreach (['string', 'language', 'translation', 'group'] as $field) {
			if (isset($_SESSION['locale_translation_filter'][$field])) {
				$query[$field] = $_SESSION['locale_translation_filter'][$field];
			}
		}
		return $query;
	}
}

if (!function_exists('_field_invoke_get_instances')) {
	/**
	 * Lists the field instances an invoke applies to, as Drupal 7's _field_invoke_get_instances() did.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param string $bundle
	 *   The bundle.
	 * @param array $options
	 *   The invoke options: deleted, and optionally field_name or field_id.
	 *
	 * @return array
	 *   The instances.
	 */
	function _field_invoke_get_instances($entity_type, $bundle, $options)
	{
		if ($options['deleted']) {
			$params = ['entity_type' => $entity_type, 'bundle' => $bundle];
			if (isset($options['field_id'])) {
				$params['field_id'] = $options['field_id'];
			}
			$instances = field_read_instances($params, ['include_deleted' => true]);
		} elseif (isset($options['field_name'])) {
			$instances = [field_info_instance($entity_type, $options['field_name'], $bundle)];
		} else {
			$instances = field_info_instances($entity_type, $bundle);
			if (isset($options['field_id'])) {
				foreach ($instances as $instance) {
					if ($instance['field_id'] == $options['field_id']) {
						$instances = [$instance];
						break;
					}
				}
			}
		}
		return $instances;
	}
}

if (!function_exists('taxonomy_field_formatter_prepare_view')) {
	/**
	 * Attaches the loaded terms to the items of a term field, as Drupal 7's version did.
	 *
	 * An item whose term does not exist is removed. An autocreate item is kept as it is.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param array $entities
	 *   The entities, keyed by ID.
	 * @param array $field
	 *   The field.
	 * @param array $instances
	 *   The instances.
	 * @param string $langcode
	 *   The language.
	 * @param array $items
	 *   The field items keyed by entity ID, changed in place.
	 * @param array $displays
	 *   The displays.
	 */
	function taxonomy_field_formatter_prepare_view(
		$entity_type,
		$entities,
		$field,
		$instances,
		$langcode,
		&$items,
		$displays,
	) {
		$tids = [];
		foreach ($entities as $id => $entity) {
			foreach ($items[$id] as $item) {
				if ($item['tid'] != 'autocreate') {
					$tids[$item['tid']] = $item['tid'];
				}
			}
		}
		if (!$tids) {
			return;
		}
		$terms = taxonomy_term_load_multiple($tids);
		foreach ($entities as $id => $entity) {
			$rekey = false;
			foreach ($items[$id] as $delta => $item) {
				if (isset($terms[$item['tid']])) {
					$items[$id][$delta]['taxonomy_term'] = $terms[$item['tid']];
				} elseif ($item['tid'] == 'autocreate') {
					continue;
				} else {
					unset($items[$id][$delta]);
					$rekey = true;
				}
			}
			if ($rekey) {
				$items[$id] = array_values($items[$id]);
			}
		}
	}
}

if (!function_exists('taxonomy_term_view')) {
	/**
	 * Builds the render array of a term, as Drupal 7's taxonomy_term_view() did.
	 *
	 * The view builder is Drupal 11's. The Drupal 7 taxonomy.css attachment and the
	 * taxonomy_term_view alter are not applied.
	 *
	 * @param object $term
	 *   The term.
	 * @param string $view_mode
	 *   The view mode.
	 * @param string|null $langcode
	 *   The language, or null for the current content language.
	 *
	 * @return array
	 *   The render array, or an empty array when the term is not an entity.
	 */
	function taxonomy_term_view($term, $view_mode = 'full', $langcode = null)
	{
		$entity = LegacyEntity::unwrap($term);
		if (!($entity instanceof EntityInterface)) {
			CompatibilityRecord::note(
				'taxonomy_term_view()',
				CompatibilityRecord::REFUSED,
				'the term is not an entity, so nothing was built',
			);
			return [];
		}
		CompatibilityRecord::note(
			'taxonomy_term_view()',
			CompatibilityRecord::CHANGED,
			'the taxonomy.css attachment and the taxonomy_term_view alter are not applied',
		);
		return Drupal::entityTypeManager()
			->getViewBuilder('taxonomy_term')
			->view($entity, $view_mode, $langcode);
	}
}

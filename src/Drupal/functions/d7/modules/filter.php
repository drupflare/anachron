<?php

/**
 * @file
 * Drupal 7 functions from modules/filter.
 */

declare(strict_types=1);

use Drupal\filter\Element\TextFormat;
use Drupal\filter\Entity\FilterFormat;
use Drupflare\Anachron\Drupal\Entity\WrappedConfigEntity;

if (!function_exists('filter_format_load')) {
	/**
	 * Loads an enabled text format, as Drupal 7's filter_format_load() did.
	 *
	 * Returns a wrapper that reads the Drupal 7 property names ('format', 'name', 'status') from
	 * the config entity. Disabled and missing formats both return false.
	 *
	 * @param string $format_id
	 *   The text format machine name.
	 *
	 * @return \Drupflare\Anachron\Drupal\Entity\WrappedConfigEntity|false
	 *   The format, or false.
	 */
	function filter_format_load($format_id)
	{
		$format = FilterFormat::load((string) $format_id);
		return $format !== null && $format->status() ? new WrappedConfigEntity($format) : false;
	}
}

if (!function_exists('filter_access')) {
	/**
	 * Checks whether an account may use a text format, as Drupal 7's filter_access() did.
	 *
	 * The fallback format is open to everyone. Any other format needs its 'use text format'
	 * permission, and a format that does not exist is denied.
	 *
	 * @param object $format
	 *   A text format, as filter_format_load() returns it.
	 * @param \Drupal\Core\Session\AccountInterface|null $account
	 *   The account to check. Defaults to the current user.
	 *
	 * @return bool
	 *   Whether the account may use the format.
	 */
	function filter_access($format, $account = null)
	{
		$format_id = (string) $format->format;
		if ($format_id === (string) \Drupal::config('filter.settings')->get('fallback_format')) {
			return true;
		}
		$entity = FilterFormat::load($format_id);
		if ($entity === null) {
			return false;
		}
		$permission = $entity->getPermissionName();
		return $permission !== false && user_access($permission, $account);
	}
}

if (!function_exists('filter_format_save')) {
	/**
	 * Saves a text format, as Drupal 7's filter_format_save() did.
	 *
	 * Core Drupal 7 filters map to their Drupal 11 plugins. Any other filter is stored as the
	 * legacy_filter plugin with its Drupal 7 record kept in the format's third-party settings.
	 * The per-filter cache flag has no Drupal 11 counterpart and is not stored.
	 *
	 * @param object $format
	 *   The format, with format, name, status, weight and filters.
	 *
	 * @return int
	 *   SAVED_NEW or SAVED_UPDATED.
	 */
	function filter_format_save($format)
	{
		$format->name = trim((string) $format->name);
		if (!isset($format->status)) {
			$format->status = 1;
		}
		if (!isset($format->weight)) {
			$format->weight = 0;
		}
		if (!isset($format->filters)) {
			$format->filters = [];
		}
		$storage = \Drupal::entityTypeManager()->getStorage('filter_format');
		$entity = $storage->load((string) $format->format);
		$isNew = $entity === null;
		if ($isNew) {
			$entity = $storage->create(['format' => (string) $format->format]);
		}
		$entity
			->set('name', $format->name)
			->set('status', (bool) $format->status)
			->set('weight', (int) $format->weight);

		$legacy = [];
		foreach ($format->filters as $name => $filter) {
			$filter = (array) $filter;
			$mapped = _legacy_filter_plugin((string) $name);
			$config = [
				'status' => !empty($filter['status']),
				'weight' => (int) ($filter['weight'] ?? 0),
				'settings' => $filter['settings'] ?? [],
			];
			if ($mapped['legacy']) {
				$legacy[$name] = $config + ['module' => $filter['module'] ?? ''];
				$config['settings'] = [
					'd7_filter' => (string) $name,
					'd7_settings' => $config['settings'],
				];
			}
			$entity->setFilterConfig($mapped['instance'], ['id' => $mapped['plugin']] + $config);
		}
		if ($legacy) {
			$entity->setThirdPartySetting('filter', 'd7_filters', $legacy);
		}
		$entity->save();
		return $isNew ? SAVED_NEW : SAVED_UPDATED;
	}
}

if (!function_exists('filter_get_filters')) {
	/**
	 * Returns the filter definitions, as Drupal 7's filter_get_filters() did.
	 *
	 * Drupal 11 filter plugins come first, then the filter_info() hooks of the modules. Each
	 * entry has title, description, module and weight. Drupal 11 plugins have no 'cache' key.
	 *
	 * @return array
	 *   Definitions keyed by filter name, sorted by title.
	 */
	function filter_get_filters()
	{
		$filters = [];
		foreach (
			\Drupal::service('plugin.manager.filter')->getDefinitions()
			as $id => $definition
		) {
			$filters[$id] = [
				'title' => (string) $definition['title'],
				'description' => (string) ($definition['description'] ?? ''),
				'module' => $definition['provider'],
				'weight' => (int) ($definition['weight'] ?? 0),
			];
		}
		foreach (module_implements('filter_info') as $module) {
			$hook = $module . '_filter_info';
			foreach ((array) $hook() as $name => $info) {
				$info['module'] = $module;
				$info += ['description' => '', 'weight' => 0];
				$filters[$name] = $info;
			}
		}
		drupal_alter('filter_info', $filters);
		uasort($filters, fn($a, $b) => strcmp((string) $a['title'], (string) $b['title']));
		return $filters;
	}
}

if (!function_exists('filter_list_format')) {
	/**
	 * Returns the filters of a text format, as Drupal 7's filter_list_format() did.
	 *
	 * @param string $format_id
	 *   The format machine name.
	 *
	 * @return array
	 *   Filter records keyed by filter name, sorted by weight, module and name.
	 */
	function filter_list_format($format_id)
	{
		$format = \Drupal::entityTypeManager()
			->getStorage('filter_format')
			->load((string) $format_id);
		if ($format === null) {
			return [];
		}
		$definitions = filter_get_filters();
		$records = [];
		foreach ($format->filters()->getAll() as $instance) {
			$config = $instance->getConfiguration();
			$name = $config['settings']['d7_filter'] ?? $config['id'];
			$record = new stdClass();
			$record->format = (string) $format_id;
			$record->name = $name;
			$record->module = $definitions[$name]['module'] ?? $config['provider'];
			$record->weight = (int) ($config['weight'] ?? 0);
			$record->status = empty($config['status']) ? 0 : 1;
			$settings = $config['settings'] ?? [];
			$record->settings = isset($settings['d7_filter'])
				? $settings['d7_settings'] ?? []
				: $settings;
			$record->title = $definitions[$name]['title'] ?? $name;
			$records[$name] = $record;
		}
		uasort(
			$records,
			fn($a, $b) => [$a->weight, $a->module, $a->name] <=> [$b->weight, $b->module, $b->name],
		);
		return $records;
	}
}

if (!function_exists('filter_format_disable')) {
	/**
	 * Disables a text format, as Drupal 7's filter_format_disable() did.
	 *
	 * The filter cache is cleared by the entity save, so Drupal 7's explicit cache clear is not
	 * repeated.
	 *
	 * @param object $format
	 *   The format, with a 'format' property.
	 */
	function filter_format_disable($format)
	{
		$entity = \Drupal::entityTypeManager()->getStorage('filter_format')->load($format->format);
		if ($entity) {
			$entity->disable()->save();
		}
		module_invoke_all('filter_format_disable', $format);
	}
}

if (!function_exists('filter_permission_name')) {
	/**
	 * Returns the permission name for a text format, as Drupal 7's filter_permission_name() did.
	 *
	 * @param object $format
	 *   The format.
	 *
	 * @return string|false
	 *   The permission, or false for the fallback format.
	 */
	function filter_permission_name($format)
	{
		if (
			isset($format->format) &&
			$format->format != \Drupal::config('filter.settings')->get('fallback_format')
		) {
			return 'use text format ' . $format->format;
		}
		return false;
	}
}

if (!function_exists('filter_dom_load')) {
	/**
	 * Parses an HTML fragment into a DOM document, as Drupal 7's filter_dom_load() did.
	 *
	 * @param string $text
	 *   The HTML fragment.
	 *
	 * @return \DOMDocument
	 *   The parsed document.
	 */
	function filter_dom_load($text)
	{
		$dom_document = new DOMDocument();
		// Ignore warnings during HTML soup loading.
		@$dom_document->loadHTML(
			'<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-strict.dtd"><html xmlns="http://www.w3.org/1999/xhtml"><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8" /></head><body>' .
				$text .
				'</body></html>',
		);
		return $dom_document;
	}
}

if (!function_exists('filter_dom_serialize')) {
	/**
	 * Serializes the body of a DOM document back to an HTML snippet, as Drupal 7 did.
	 *
	 * @param \DOMDocument $dom_document
	 *   The document.
	 *
	 * @return string
	 *   The serialized body content.
	 */
	function filter_dom_serialize($dom_document)
	{
		$body_node = $dom_document->getElementsByTagName('body')->item(0);
		$body_content = '';
		if ($body_node !== null) {
			foreach ($body_node->getElementsByTagName('script') as $node) {
				_anachron_d7_filter_dom_escape_cdata($dom_document, $node);
			}
			foreach ($body_node->getElementsByTagName('style') as $node) {
				_anachron_d7_filter_dom_escape_cdata($dom_document, $node, '/*', '*/');
			}
			foreach ($body_node->childNodes as $child_node) {
				$body_content .= $dom_document->saveXML($child_node);
			}
			return preg_replace('|<([^> ]*)/>|i', '<$1 />', $body_content);
		}
		return $body_content;
	}
}

if (!function_exists('_filter_htmlcorrector')) {
	/**
	 * Corrects broken HTML by parsing and serializing it, as Drupal 7's filter did.
	 *
	 * @param string $text
	 *   The HTML.
	 *
	 * @return string
	 *   The corrected HTML.
	 */
	function _filter_htmlcorrector($text)
	{
		return filter_dom_serialize(filter_dom_load($text));
	}
}

if (!function_exists('filter_format_exists')) {
	/**
	 * Tells whether a text format exists, as Drupal 7's filter_format_exists() did.
	 *
	 * A disabled format still exists, as it did in Drupal 7.
	 *
	 * @param string $format_id
	 *   The format ID.
	 *
	 * @return bool
	 *   True when the format exists.
	 */
	function filter_format_exists($format_id)
	{
		return FilterFormat::load((string) $format_id) !== null;
	}
}

if (!function_exists('filter_process_format')) {
	/**
	 * Expands a text format element, as Drupal 7's filter_process_format() did.
	 */
	function filter_process_format($element, &$form_state = null, &$complete_form = [])
	{
		return TextFormat::processFormat($element, $form_state, $complete_form);
	}
}

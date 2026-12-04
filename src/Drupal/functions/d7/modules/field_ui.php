<?php

/**
 * @file
 * Drupal 7 functions from modules/field_ui.
 */

declare(strict_types=1);

use Drupal\Core\Url;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

if (!function_exists('_field_ui_bundle_admin_path')) {
	/**
	 * Returns a bundle's administration path, as Drupal 7's field_ui did.
	 *
	 * Drupal 11 bundles are edited on the route the entity type names as field_ui_base_route, with
	 * the bundle entity's ID. Null when the entity type names no such route.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param string $bundle_name
	 *   The bundle name.
	 *
	 * @return string|null
	 *   The path, or null.
	 */
	function _field_ui_bundle_admin_path($entity_type, $bundle_name): ?string
	{
		$definition = \Drupal::entityTypeManager()->getDefinition($entity_type);
		$route = $definition->get('field_ui_base_route');
		if (!is_string($route) || $route === '') {
			return null;
		}
		try {
			$parameters = [$definition->getBundleEntityType() => $bundle_name];
			return Url::fromRoute($route, $parameters)->toString();
		} catch (RouteNotFoundException) {
			return null;
		}
	}
}

if (!function_exists('field_ui_formatter_options')) {
	/**
	 * Lists the formatters that work with each field type, as Drupal 7's field_ui_formatter_options() did.
	 */
	function field_ui_formatter_options($field_type = null)
	{
		static $options = null;
		if ($options === null) {
			$field_types = field_info_field_types();
			$options = [];
			foreach (field_info_formatter_types() as $name => $formatter) {
				foreach ($formatter['field types'] as $formatter_field_type) {
					if (isset($field_types[$formatter_field_type])) {
						$options[$formatter_field_type][$name] = $formatter['label'];
					}
				}
			}
		}
		if ($field_type) {
			return !empty($options[$field_type]) ? $options[$field_type] : [];
		}
		return $options;
	}
}

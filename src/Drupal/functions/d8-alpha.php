<?php

/**
 * @file
 * Functions from the Drupal 8 alpha releases that Drupal 11 and Drupal 12 core do not define.
 */

declare(strict_types=1);

if (!function_exists('config')) {
	/**
	 * Returns the editable config object for a name, as Drupal 8 alpha's config() did.
	 */
	function config(string $name)
	{
		return Drupal::configFactory()->getEditable($name);
	}
}

if (!function_exists('config_get_storage_names_with_prefix')) {
	/**
	 * Lists the stored config names that start with a prefix, as Drupal 8 alpha did.
	 */
	function config_get_storage_names_with_prefix(string $prefix = ''): array
	{
		return Drupal::service('config.storage')->listAll($prefix);
	}
}

if (!function_exists('system_config_form')) {
	/**
	 * Returns the settings form with its save button, as Drupal 8 alpha's system_config_form() did.
	 *
	 * The form state is not typed: Drupal 8 and later callers pass a form state object.
	 *
	 * @param array $form
	 *   The form.
	 * @param mixed $form_state
	 *   The form state, unused.
	 *
	 * @return array
	 *   The form from system_settings_form().
	 */
	function system_config_form(array $form, &$form_state)
	{
		return system_settings_form($form);
	}
}

if (!function_exists('entity_get_bundles')) {
	/**
	 * Returns the bundles of an entity type, or of every entity type, as Drupal 8 alpha did.
	 *
	 * @param string|null $entity_type
	 *   The entity type, or null for all of them.
	 *
	 * @return array
	 *   The bundle info, keyed by bundle for one type and by type then bundle for all.
	 */
	function entity_get_bundles(?string $entity_type = null)
	{
		$info = Drupal::service('entity_type.bundle.info');
		return $entity_type === null
			? $info->getAllBundleInfo()
			: $info->getBundleInfo($entity_type);
	}
}

if (!function_exists('entity_get_display')) {
	/**
	 * Returns the view display of a bundle and view mode, as Drupal 8 alpha did.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param string $bundle
	 *   The bundle.
	 * @param string $view_mode
	 *   The view mode.
	 *
	 * @return \Drupal\Core\Entity\Display\EntityViewDisplayInterface
	 *   The display, from core's display repository.
	 */
	function entity_get_display(string $entity_type, string $bundle, string $view_mode)
	{
		return Drupal::service('entity_display.repository')->getViewDisplay(
			$entity_type,
			$bundle,
			$view_mode,
		);
	}
}

if (!function_exists('entity_get_form_display')) {
	/**
	 * Returns the form display of a bundle and form mode, as Drupal 8 alpha did.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param string $bundle
	 *   The bundle.
	 * @param string $form_mode
	 *   The form mode.
	 *
	 * @return \Drupal\Core\Entity\Display\EntityFormDisplayInterface
	 *   The display, from core's display repository.
	 */
	function entity_get_form_display(string $entity_type, string $bundle, string $form_mode)
	{
		return Drupal::service('entity_display.repository')->getFormDisplay(
			$entity_type,
			$bundle,
			$form_mode,
		);
	}
}

// the drupal 7 entity module declares entity_delete_multiple, so the rewriter renames the calls
if (!function_exists('legacy_entity_delete_multiple')) {
	/**
	 * Deletes the entities with the given ids, as Drupal 8 alpha did.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param array $ids
	 *   The ids of the entities to delete.
	 */
	function legacy_entity_delete_multiple(string $entity_type, array $ids): void
	{
		$storage = Drupal::entityTypeManager()->getStorage($entity_type);
		$storage->delete($storage->loadMultiple($ids));
	}
}

if (!function_exists('cache')) {
	/**
	 * Returns the cache backend of a bin, as Drupal 8 alpha's cache() did.
	 *
	 * @param string $bin
	 *   The cache bin.
	 *
	 * @return \Drupal\Core\Cache\CacheBackendInterface
	 *   The backend.
	 */
	function cache(string $bin = 'cache')
	{
		return Drupal::cache($bin);
	}
}

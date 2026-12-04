<?php

/**
 * @file
 * Drupal 7 functions from modules/translation.
 */

declare(strict_types=1);

if (!function_exists('translation_supported_type')) {
	/**
	 * Tells whether translation is enabled for a content type, as Drupal 7's translation_supported_type() did.
	 *
	 * @param string $type
	 *   The content type machine name.
	 *
	 * @return bool
	 *   True when the type is translatable (TRANSLATION_ENABLED, value 1).
	 */
	function translation_supported_type($type)
	{
		return variable_get('language_content_type_' . $type, 0) == 1;
	}
}

if (!function_exists('translation_node_get_translations')) {
	/**
	 * Returns the translations of a node keyed by language, as Drupal 7 did.
	 *
	 * Drupal 11 keeps translations as entity translations, so the translation set is the node with the
	 * given id and its translations. Translations the current user may not view are left out.
	 *
	 * @param int $tnid
	 *   The node id of the translation source.
	 *
	 * @return array|null
	 *   The translations as objects with nid, type, uid, status, title and language, or null for an invalid id.
	 */
	function translation_node_get_translations($tnid)
	{
		if (is_numeric($tnid) && $tnid) {
			$translations = &drupal_static(__FUNCTION__, []);

			if (!isset($translations[$tnid])) {
				$translations[$tnid] = [];
				$node = \Drupal::entityTypeManager()->getStorage('node')->load($tnid);
				if ($node) {
					foreach ($node->getTranslationLanguages(false) as $language) {
						$translation = $node->getTranslation($language->getId());
						if (!$translation->access('view')) {
							continue;
						}
						$translations[$tnid][$language->getId()] = (object) [
							'nid' => $translation->id(),
							'type' => $translation->bundle(),
							'uid' => $translation->getOwnerId(),
							'status' => (int) $translation->isPublished(),
							'title' => $translation->label(),
							'language' => $language->getId(),
						];
					}
				}
			}
			return $translations[$tnid];
		}
		return null;
	}
}

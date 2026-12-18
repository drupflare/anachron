<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Field;

/**
 * The field info service of the Drupal 8 alpha releases, as `Drupal\field\Field::fieldInfo()` gave it.
 *
 * Fields come back as objects with the keys `field_info_fields()` lists.
 */
final class LegacyFieldInfo
{
	/**
	 * Answers the field with a Drupal 7 integer id, or null when no field has it.
	 */
	public function getFieldById(int|string $id): ?object
	{
		foreach (field_info_fields() as $name => $field) {
			if (LegacyFieldIds::storageId($name) === (int) $id) {
				return (object) $field;
			}
		}
		return null;
	}

	public function getField(string $field_name): ?object
	{
		$field = field_info_field($field_name);
		return $field === null ? null : (object) $field;
	}
}

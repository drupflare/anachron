<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Field;

/**
 * Gives each Drupal 7 field storage and field instance a stable integer id, as Drupal 7 rows had.
 *
 * Drupal 11 identifies a field by a string. The ids are kept in state, so an id never changes once
 * a field has one, and they are not reused.
 */
final class LegacyFieldIds
{
	public const STATE_KEY = 'anachron.d7_field_ids';

	/**
	 * The id of a field storage, by field name.
	 */
	public static function storageId(string $field_name): int
	{
		return self::idFor("field:$field_name");
	}

	/**
	 * The id of a field instance, by its config id (entity type, bundle and field name).
	 */
	public static function instanceId(string $config_id): int
	{
		return self::idFor("instance:$config_id");
	}

	private static function idFor(string $key): int
	{
		$state = \Drupal::state();
		$ids = $state->get(self::STATE_KEY, []);
		if (!isset($ids[$key])) {
			$ids[$key] = $ids === [] ? 1 : max($ids) + 1;
			$state->set(self::STATE_KEY, $ids);
		}
		return $ids[$key];
	}
}

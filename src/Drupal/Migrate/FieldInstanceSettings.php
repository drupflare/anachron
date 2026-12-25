<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Migrate;

use Drupal\field\Plugin\migrate\process\d7\FieldInstanceSettings as CoreFieldInstanceSettings;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\Row;

/**
 * Core's D7 field-instance settings process plugin, with a missing sort key filled in.
 */
final class FieldInstanceSettings extends CoreFieldInstanceSettings
{
	/**
	 * {@inheritdoc}
	 */
	public function transform(
		$value,
		MigrateExecutableInterface $migrate_executable,
		Row $row,
		$destination_property,
	) {
		if ($row->getSourceProperty('type') === 'entityreference') {
			$value[2] = self::withSortKey($value[2]);
		}
		return parent::transform($value, $migrate_executable, $row, $destination_property);
	}

	/**
	 * Gives a missing or null sort key the empty value core's array_filter() accepts.
	 *
	 * @param array<string, mixed> $fieldDefinition
	 *   The D7 field definition row.
	 *
	 * @return array<string, mixed>
	 *   The row, with the sort key set when it was missing.
	 */
	private static function withSortKey(array $fieldDefinition): array
	{
		$data = unserialize($fieldDefinition['data'], ['allowed_classes' => false]);
		$settings = $data['settings'] ?? null;
		if (!is_array($settings) || is_array($settings['handler_settings']['sort'] ?? null)) {
			return $fieldDefinition;
		}
		if (!is_array($settings['handler_settings'] ?? null)) {
			$settings['handler_settings'] = [];
		}
		$settings['handler_settings']['sort'] = [];
		$data['settings'] = $settings;
		$fieldDefinition['data'] = serialize($data);
		return $fieldDefinition;
	}
}

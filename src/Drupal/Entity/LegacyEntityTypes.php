<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Entity;

/**
 * Entity types that a Drupal 7 module declares with `hook_entity_info()`.
 *
 * Drupal 11 has no such hook, so these types have no entity type definition and no storage. They
 * are read from the module's procedural implementation and loaded by the Drupal 7 controller class
 * the declaration names. A type Drupal 11 defines wins over a declaration of the same name.
 *
 * The answer is rebuilt on every call: a static copy would survive into the next request of a
 * persistent worker.
 */
final class LegacyEntityTypes
{
	/**
	 * Lists the declared types, with the defaults Drupal 7 filled in.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function declared(): array
	{
		$manager = \Drupal::entityTypeManager();
		$declared = [];
		foreach (array_keys(\Drupal::moduleHandler()->getModuleList()) as $module) {
			$hook = $module . '_entity_info';
			if (!function_exists($hook)) {
				continue;
			}
			foreach ((array) $hook() as $type => $info) {
				if (!$manager->hasDefinition((string) $type) && is_array($info)) {
					$declared[(string) $type] = self::complete(
						(string) $type,
						$info + ['module' => $module],
					);
				}
			}
		}
		return $declared;
	}

	/**
	 * Answers one declared type, or an empty array when no module declares it.
	 *
	 * @return array<string, mixed>
	 */
	public static function find(string $type): array
	{
		return self::declared()[$type] ?? [];
	}

	/**
	 * Fills the keys `entity_get_info()` added to every Drupal 7 declaration.
	 *
	 * @param array<string, mixed> $info
	 *
	 * @return array<string, mixed>
	 */
	private static function complete(string $type, array $info): array
	{
		$info += [
			'label' => $type,
			'controller class' => 'DrupalDefaultEntityController',
			'fieldable' => false,
			'static cache' => true,
			'load hook' => $type . '_load',
			'entity keys' => [],
			'bundles' => [],
			'view modes' => [],
		];
		$info['entity keys'] += ['revision' => '', 'bundle' => ''];
		if ($info['bundles'] === []) {
			$info['bundles'] = [$type => ['label' => $info['label']]];
		}
		$info['schema_fields_sql'] = ['base table' => [], 'revision table' => []];
		foreach (['base table', 'revision table'] as $key) {
			$schema = isset($info[$key]) ? drupal_get_schema((string) $info[$key]) : false;
			if (is_array($schema)) {
				$info['schema_fields_sql'][$key] = array_keys($schema['fields']);
			}
		}
		return $info;
	}
}

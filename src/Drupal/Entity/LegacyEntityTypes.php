<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Entity;

use Drupal\Core\Entity\ContentEntityType;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityViewBuilder;
use Drupflare\Anachron\Drupal\Extension\DrupalSevenFailure;

/**
 * Entity types that a Drupal 7 module declares with `hook_entity_info()`.
 *
 * Drupal 11 has no such hook. These types are read from the module's procedural implementation and
 * loaded and saved by the Drupal 7 controller class the declaration names. A fieldable one with an
 * integer id also gets a Drupal 11 definition over its base table, so fields attach to it. A type
 * Drupal 11 defines wins over a declaration of the same name.
 *
 * The answer is rebuilt on every call: a static copy would survive into the next request of a
 * persistent worker.
 */
final class LegacyEntityTypes
{
	// set on the drupal 11 definition of a declared type
	public const MARK = 'anachron_declared';

	/**
	 * Lists the declared types, with the defaults Drupal 7 filled in.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function declared(): array
	{
		return array_map(static function (array $info): array {
			// drupal 7's t() returned a string, which callers index into
			$info['label'] = (string) $info['label'];
			return $info;
		}, self::read(static fn(string $type): bool => !self::isCore($type)));
	}

	/**
	 * Tells whether Drupal 11 itself defines the type.
	 */
	public static function isCore(string $type): bool
	{
		$definition = \Drupal::entityTypeManager()->getDefinition($type, false);
		return $definition !== null && $definition->get(self::MARK) !== true;
	}

	/**
	 * Builds the Drupal 11 definitions of the declared types that can hold fields.
	 *
	 * @param array<string, EntityTypeInterface> $taken
	 *   The types Drupal 11 defines.
	 *
	 * @return array<string, ContentEntityType>
	 */
	public static function definitions(array $taken): array
	{
		static $building = false;
		// a hook that asks for entity types while these are built sees only drupal's own
		if ($building) {
			return [];
		}
		$building = true;
		try {
			$definitions = [];
			foreach (
				self::read(static fn(string $type): bool => !isset($taken[$type]))
				as $type => $info
			) {
				$definition = self::definition($type, $info);
				if ($definition !== null) {
					$definitions[$type] = $definition;
				}
			}
			return $definitions;
		} finally {
			$building = false;
		}
	}

	/**
	 * @param \Closure(string): bool $wanted
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function read(\Closure $wanted): array
	{
		$declared = [];
		foreach (array_keys(\Drupal::moduleHandler()->getModuleList()) as $module) {
			$hook = $module . '_entity_info';
			if (!function_exists($hook)) {
				continue;
			}
			foreach ((array) DrupalSevenFailure::run($hook, $hook, [], []) as $type => $info) {
				if (is_array($info) && $wanted((string) $type)) {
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
	 * @param array<string, mixed> $info
	 */
	private static function definition(string $type, array $info): ?ContentEntityType
	{
		$table = $info['base table'] ?? null;
		if (empty($info['fieldable']) || !is_string($table) || strlen($type) > 32) {
			return null;
		}
		$schema = drupal_get_schema($table);
		$id = (string) ($info['entity keys']['id'] ?? '');
		if (!in_array($schema['fields'][$id]['type'] ?? '', ['serial', 'int'], true)) {
			return null;
		}
		$keys = ['id' => $id];
		$bundle = (string) ($info['entity keys']['bundle'] ?? '');
		if (isset($schema['fields'][$bundle])) {
			$keys['bundle'] = $bundle;
		}
		return new ContentEntityType([
			'id' => $type,
			'label' => $info['label'],
			'provider' => $info['module'],
			'class' => DeclaredEntity::class,
			'base_table' => $table,
			'entity_keys' => $keys,
			'handlers' => [
				'storage' => DeclaredStorage::class,
				'storage_schema' => DeclaredStorageSchema::class,
				'view_builder' => EntityViewBuilder::class,
			],
			'internal' => true,
			'static_cache' => false,
			'persistent_cache' => false,
			'render_cache' => false,
			self::MARK => true,
		]);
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

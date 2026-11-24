<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Entity;

use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Builds the Drupal 7 `entity_get_info()` array from Drupal 11 entity type definitions.
 *
 * Only keys that map one to one are given. The callbacks Drupal 7 carried (`load hook`,
 * `uri callback`, `access callback`) have no equivalent and are left out, so legacy code that
 * tests for one finds it missing instead of calling something that is not the same thing. The
 * exception is `controller class`: Drupal 7 set it on every type and contrib code passes it to
 * `class_implements()` unguarded, so it names `DrupalDefaultEntityController`, a class whose
 * methods all refuse.
 */
final class LegacyEntityInfo
{
	private const KEYS = [
		'id' => 'id',
		'revision' => 'revision',
		'bundle' => 'bundle',
		'label' => 'label',
		'language' => 'langcode',
		'uuid' => 'uuid',
	];

	public function __construct(
		private readonly EntityTypeManagerInterface $manager,
		private readonly EntityTypeBundleInfoInterface $bundles,
		private readonly EntityDisplayRepositoryInterface $displays,
	) {}

	/**
	 * Describes one entity type, or every type.
	 *
	 * @return array<string, mixed>
	 */
	public function get(?string $entity_type = null): array
	{
		if ($entity_type === null) {
			$info = [];
			foreach ($this->manager->getDefinitions() as $id => $definition) {
				$info[$id] = $this->describe($definition);
			}
			return $info + LegacyEntityTypes::declared();
		}
		return $this->manager->hasDefinition($entity_type)
			? $this->describe($this->manager->getDefinition($entity_type))
			: LegacyEntityTypes::find($entity_type);
	}

	/**
	 * Describes one entity type in the Drupal 7 shape.
	 *
	 * @return array<string, mixed>
	 */
	private function describe(EntityTypeInterface $type): array
	{
		$id = $type->id();
		$keys = $type->getKeys();
		$entity_keys = ['revision' => '', 'bundle' => ''];
		foreach (self::KEYS as $legacy => $modern) {
			if (!empty($keys[$modern])) {
				$entity_keys[$legacy] = $keys[$modern];
			}
		}
		$info = [
			'label' => (string) $type->getLabel(),
			'module' => $type->getProvider(),
			'entity class' => $type->getClass(),
			'controller class' => 'DrupalDefaultEntityController',
			'fieldable' => $type->entityClassImplements(FieldableEntityInterface::class),
			'entity keys' => $entity_keys,
			'bundles' => [],
			'view modes' => [],
		];
		foreach (
			['base table' => 'getBaseTable', 'revision table' => 'getRevisionTable']
			as $key => $getter
		) {
			$table = $type->$getter();
			if (is_string($table) && $table !== '') {
				$info[$key] = $table;
			}
		}
		foreach ($this->bundles->getBundleInfo($id) as $bundle => $bundle_info) {
			$info['bundles'][$bundle] = ['label' => (string) ($bundle_info['label'] ?? $bundle)];
		}
		foreach ($this->displays->getViewModes($id) as $mode => $view_mode) {
			$info['view modes'][$mode] = ['label' => (string) ($view_mode['label'] ?? $mode)];
		}
		return $info;
	}
}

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
 * Only keys that map one to one are given. For a Drupal 11 type the callbacks Drupal 7 carried
 * (`load hook`, `uri callback`, `access callback`) have no equivalent and are left out. A declared
 * type keeps the callbacks its module declared. `controller class` is set on every type, as Drupal
 * 7 did, and names `DrupalDefaultEntityController` for a Drupal 11 type, whose load refuses.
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
		$alters = \Drupal::moduleHandler()->hasImplementations('entity_info_alter');
		if ($entity_type === null || $alters) {
			$info = $this->all();
			\Drupal::moduleHandler()->alter('entity_info', $info);
			// an alter may add to a type whose module is not installed yet; drupal 7 only warned
			foreach ($info as &$one) {
				$one += ['controller class' => 'DrupalDefaultEntityController'];
			}
			unset($one);
			return $entity_type === null ? $info : $info[$entity_type] ?? [];
		}
		return LegacyEntityTypes::isCore($entity_type)
			? $this->describe($this->manager->getDefinition($entity_type))
			: LegacyEntityTypes::find($entity_type);
	}

	/**
	 * Describes every type, the Drupal 11 ones and the declared ones.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function all(): array
	{
		$info = [];
		foreach ($this->manager->getDefinitions() as $id => $definition) {
			if ($definition->get(LegacyEntityTypes::MARK) !== true) {
				$info[$id] = $this->describe($definition);
			}
		}
		return $info + LegacyEntityTypes::declared();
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

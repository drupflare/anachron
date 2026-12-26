<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\Language\LanguageInterface;

/**
 * Field storage for a declared entity type.
 *
 * The Drupal 7 controller owns the base table, so this class only reads and writes the dedicated
 * field tables, and runs none of the entity hooks the controller already runs.
 */
final class DeclaredStorage extends SqlContentEntityStorage
{
	/**
	 * Reads the stored field values, keyed by id, field name, language code and delta.
	 *
	 * @param array<int|string, string> $bundles
	 *   The bundle of each entity, keyed by id.
	 *
	 * @return array<int|string, array<string, mixed>>
	 */
	public function readFields(array $bundles): array
	{
		$values = [];
		foreach ($bundles as $id => $bundle) {
			$values[$id] = $this->bundleKey
				? [$this->bundleKey => [LanguageInterface::LANGCODE_DEFAULT => $bundle]]
				: [];
		}
		$translations = [];
		// core reads its own copies here, which predate a field this request created
		$this->fieldStorageDefinitions = $this->entityFieldManager->getFieldStorageDefinitions(
			$this->entityTypeId,
		);
		$this->tableMapping = $this->getTableMapping($this->fieldStorageDefinitions);
		$this->loadFromDedicatedTables($values, false, $translations);
		return $values;
	}

	/**
	 * Creates the unsaved entity that holds an object's field values.
	 *
	 * @param array<string, int|string> $keys
	 */
	public function holder(array $keys): ContentEntityInterface
	{
		$entity = $this->create($keys);
		return $entity instanceof ContentEntityInterface
			? $entity
			: throw new \LogicException("$this->entityTypeId is not a content entity type");
	}

	/**
	 * @param list<string> $names
	 *   The fields to write; the others keep what is stored.
	 */
	public function writeFields(ContentEntityInterface $entity, array $names, bool $update): void
	{
		foreach ($names as $name) {
			$entity->get($name)->preSave();
		}
		$this->saveToDedicatedTables($entity, $update, $names);
		foreach ($names as $name) {
			$entity->get($name)->postSave($update);
		}
		$this->resetCache([$entity->id()]);
	}

	public function dropFields(ContentEntityInterface $entity): void
	{
		foreach ($entity->getFields() as $items) {
			$items->delete();
		}
		$this->deleteFromDedicatedTables([$entity->id()]);
		$this->resetCache([$entity->id()]);
	}

	// drupal 7 let a module uninstall with its rows in place
	public function hasData()
	{
		return false;
	}

	protected function invokeHook($hook, EntityInterface $entity) {}

	protected function invokeStorageLoadHook(array &$entities) {}

	protected function postLoad(array &$entities) {}
}

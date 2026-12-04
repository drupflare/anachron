<?php

declare(strict_types=1);

use Drupflare\Anachron\Php\CompatibilityRecord;

// the fallback for sites without the Entity module; loaded by src/Drupal/legacy-entity-api.php
class EntityAPIController extends DrupalDefaultEntityController
{
	public function create(array $values = [])
	{
		$values += ['is_new' => true];
		if (!empty($this->entityInfo['entity class'])) {
			$class = $this->entityInfo['entity class'];
			return new $class($values, $this->entityType);
		}
		return (object) $values;
	}

	public function save($entity, $transaction = null)
	{
		$transaction ??= db_transaction();
		try {
			if (!empty($entity->{$this->idKey}) && !isset($entity->original)) {
				$this->resetCache([$entity->{$this->idKey}]);
				$loaded = $this->load([$entity->{$this->idKey}]);
				$entity->original = $loaded[$entity->{$this->idKey}] ?? false;
			}
			$entity->is_new = !empty($entity->is_new) || empty($entity->{$this->idKey});
			$this->invoke('presave', $entity);
			if ($entity->is_new) {
				$return = drupal_write_record($this->entityInfo['base table'], $entity);
				$this->invoke('insert', $entity);
			} else {
				$return = drupal_write_record(
					$this->entityInfo['base table'],
					$entity,
					$this->idKey,
				);
				$this->resetCache([$entity->{$this->idKey}]);
				$this->invoke('update', $entity);
			}
			if ($this->revisionKey) {
				CompatibilityRecord::note(
					'EntityAPIController::save()',
					CompatibilityRecord::REFUSED,
					"the revisions of $this->entityType are not written by the fallback controller",
				);
			}
			db_ignore_slave();
			unset($entity->is_new, $entity->is_new_revision, $entity->original);
			return $return;
		} catch (\Exception $e) {
			$transaction->rollback();
			watchdog_exception($this->entityType, $e);
			throw $e;
		}
	}

	public function delete($ids, $transaction = null)
	{
		$entities = $ids ? $this->load($ids) : false;
		if (!$entities) {
			return;
		}
		$transaction ??= db_transaction();
		try {
			$ids = array_keys($entities);
			db_delete($this->entityInfo['base table'])
				->condition($this->idKey, $ids, 'IN')
				->execute();
			if ($this->revisionTable !== null) {
				db_delete($this->revisionTable)->condition($this->idKey, $ids, 'IN')->execute();
			}
			$this->resetCache($ids);
			foreach ($entities as $entity) {
				$this->invoke('delete', $entity);
			}
			db_ignore_slave();
		} catch (\Exception $e) {
			$transaction->rollback();
			watchdog_exception($this->entityType, $e);
			throw $e;
		}
	}

	public function invoke($hook, $entity)
	{
		$field_attach_hook = $hook === 'revision_delete' ? 'delete_revision' : $hook;
		$function = 'field_attach_' . $field_attach_hook;
		if (!empty($this->entityInfo['fieldable']) && function_exists($function)) {
			$function($this->entityType, $entity);
		}
		module_invoke_all($this->entityType . '_' . $hook, $entity);
		if (in_array($hook, ['presave', 'insert', 'update', 'delete'], true)) {
			module_invoke_all('entity_' . $hook, $entity, $this->entityType);
		}
		if (module_exists('rules') && function_exists('rules_invoke_event')) {
			rules_invoke_event($this->entityType . '_' . $hook, $entity);
		}
	}

	public function query($ids, $conditions, $revision_id = false)
	{
		return $this->buildQuery($ids, $conditions, $revision_id)->execute();
	}

	public function export($entity, $prefix = '')
	{
		return $this->refuse('export');
	}

	public function import($export)
	{
		return $this->refuse('import');
	}

	public function view($entities, $view_mode = 'full', $langcode = null, $page = null)
	{
		return $this->refuse('view');
	}

	public function buildContent($entity, $view_mode = 'full', $langcode = null, $content = [])
	{
		return $this->refuse('buildContent');
	}

	public function deleteRevision($revision_id)
	{
		return $this->refuse('deleteRevision');
	}

	private function refuse(string $method)
	{
		CompatibilityRecord::note(
			"EntityAPIController::$method()",
			CompatibilityRecord::REFUSED,
			"the fallback controller for $this->entityType does not provide $method()",
		);
		return null;
	}
}

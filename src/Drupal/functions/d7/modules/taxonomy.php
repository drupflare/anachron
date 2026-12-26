<?php

/**
 * @file
 * Drupal 7 functions from modules/taxonomy.
 */

declare(strict_types=1);

use Drupal\Core\Entity\EntityInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\TermInterface;
use Drupal\taxonomy\TermStorageInterface;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupflare\Anachron\Drupal\Entity\WrappedContentEntity;

if (!function_exists('taxonomy_term_load_multiple')) {
	/**
	 * Loads taxonomy terms by ID and conditions, as Drupal 7's taxonomy_term_load_multiple() did.
	 *
	 * Terms are returned as entities, like taxonomy_term_load(). An empty ID list with no
	 * conditions loads every term.
	 *
	 * @param array<int|string> $tids
	 *   The term IDs.
	 * @param array<string, mixed> $conditions
	 *   Property conditions. Drupal 11 names the vocabulary property `vid`.
	 *
	 * @return array<int|string, EntityInterface>
	 *   The terms keyed by ID.
	 */
	function taxonomy_term_load_multiple(array $tids = [], array $conditions = []): array
	{
		return anachron_d7_load_entities('taxonomy_term', $tids, $conditions);
	}
}

if (!function_exists('taxonomy_vocabulary_machine_name_load')) {
	/**
	 * Returns a vocabulary by machine name, as Drupal 7 did.
	 *
	 * @return object|false
	 *   The vocabulary, or false when none has that machine name.
	 */
	function taxonomy_vocabulary_machine_name_load(?string $name): object|false
	{
		$vocabulary = $name === null ? null : Vocabulary::load($name);
		return $vocabulary === null ? false : anachron_taxonomy_vocabulary_object($vocabulary);
	}
}

if (!function_exists('taxonomy_vocabulary_load_multiple')) {
	/**
	 * Loads vocabularies by vid and conditions, as Drupal 7's taxonomy_vocabulary_load_multiple().
	 *
	 * @param array<int|string> $vids
	 *   The vids. An empty list loads every vocabulary.
	 * @param array<string, mixed> $conditions
	 *   Column conditions: vid, name, machine_name, description, hierarchy, module or weight.
	 *
	 * @return array<int, object>
	 *   The vocabularies keyed by vid.
	 */
	function taxonomy_vocabulary_load_multiple(array $vids = [], array $conditions = []): array
	{
		$unknown = array_diff(array_keys($conditions), [
			'vid',
			'name',
			'machine_name',
			'description',
			'hierarchy',
			'module',
			'weight',
		]);
		if ($unknown !== []) {
			throw new InvalidArgumentException(
				'taxonomy_vocabulary_load_multiple(): no vocabulary column ' .
					implode(', ', $unknown),
			);
		}
		$loaded = [];
		foreach (Vocabulary::loadMultiple() as $vocabulary) {
			$object = anachron_taxonomy_vocabulary_object($vocabulary);
			$wanted = array_map('strval', $vids);
			if ($vids !== [] && !in_array((string) $object->vid, $wanted, true)) {
				continue;
			}
			foreach ($conditions as $column => $value) {
				if ((string) $object->{$column} !== (string) $value) {
					continue 2;
				}
			}
			$loaded[$object->vid] = $object;
		}
		return $loaded;
	}
}

if (!function_exists('taxonomy_vocabulary_load')) {
	/**
	 * Returns one vocabulary by vid, as Drupal 7's taxonomy_vocabulary_load() did.
	 *
	 * @return object|false
	 *   The vocabulary, or false when no vocabulary has that vid.
	 */
	function taxonomy_vocabulary_load(int|string $vid): object|false
	{
		$vocabularies = taxonomy_vocabulary_load_multiple([$vid]);
		return reset($vocabularies);
	}
}

if (!function_exists('taxonomy_vocabulary_get_names')) {
	/**
	 * Lists the vocabulary names keyed by machine name, as Drupal 7 did.
	 *
	 * @return array<string, object>
	 *   Each with name, machine_name and vid.
	 */
	function taxonomy_vocabulary_get_names(): array
	{
		$names = [];
		foreach (Vocabulary::loadMultiple() as $vocabulary) {
			$object = anachron_taxonomy_vocabulary_object($vocabulary);
			$names[$object->machine_name] = (object) [
				'name' => $object->name,
				'machine_name' => $object->machine_name,
				'vid' => $object->vid,
			];
		}
		return $names;
	}
}

if (!function_exists('taxonomy_vocabulary_save')) {
	/**
	 * Saves a vocabulary, as Drupal 7's taxonomy_vocabulary_save() did.
	 *
	 * A new vocabulary gets the next vid and its term field bundle. A changed machine name makes a
	 * new vocabulary that takes the terms, the term field instances and the vid; the old one is
	 * deleted. Term IDs are kept.
	 *
	 * @param object $vocabulary
	 *   Keys: name, machine_name, description, weight, hierarchy, and vid when it exists.
	 *
	 * @return int
	 *   SAVED_NEW (1) or SAVED_UPDATED (2).
	 */
	function taxonomy_vocabulary_save(object $vocabulary): int
	{
		$vocabulary->name = trim((string) ($vocabulary->name ?? ''));
		$existing = empty($vocabulary->vid)
			? null
			: anachron_taxonomy_vocabulary_by_vid($vocabulary->vid);
		$properties = [
			'name' => $vocabulary->name,
			'description' => (string) ($vocabulary->description ?? ''),
			'weight' => (int) ($vocabulary->weight ?? 0),
		];
		$hierarchy = (int) ($vocabulary->hierarchy ?? 0);
		$vocabulary->module = 'taxonomy';
		if ($existing === null) {
			$entity = Vocabulary::create(['vid' => $vocabulary->machine_name] + $properties);
			$entity->setThirdPartySetting('taxonomy', 'hierarchy', $hierarchy);
			$vocabulary->vid = anachron_taxonomy_vid($entity);
			field_attach_create_bundle('taxonomy_term', $vocabulary->machine_name);
			return SAVED_NEW;
		}
		$old = $existing->id();
		$new = (string) ($vocabulary->machine_name ?? $old);
		$vid = anachron_taxonomy_vid($existing);
		$vocabulary->vid = $vid;
		if ($new === $old) {
			foreach ($properties as $key => $value) {
				$existing->set($key, $value);
			}
			$existing->setThirdPartySetting('taxonomy', 'hierarchy', $hierarchy);
			return $existing->save();
		}
		$renamed = Vocabulary::create(['vid' => $new] + $properties);
		$renamed->setThirdPartySetting('taxonomy', 'hierarchy', $hierarchy);
		$renamed->setThirdPartySetting('taxonomy', 'vid', $vid);
		$renamed->save();
		$storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
		foreach ($storage->loadByProperties(['vid' => $old]) as $term) {
			$term->set('vid', $new);
			$term->save();
		}
		field_attach_rename_bundle('taxonomy_term', $old, $new);
		$existing->delete();
		$vocabulary->machine_name = $new;
		return SAVED_UPDATED;
	}
}

if (!function_exists('taxonomy_vocabulary_delete')) {
	/**
	 * Deletes a vocabulary, its terms, and its taxonomy fields' references to it, as Drupal 7 did.
	 *
	 * A taxonomy field that referenced only this vocabulary is deleted with it. A field that
	 * referenced other vocabularies keeps them.
	 *
	 * @param int|string $vid
	 *   The vocabulary vid.
	 *
	 * @return int
	 *   SAVED_DELETED (3). A vid with no vocabulary changes nothing.
	 */
	function taxonomy_vocabulary_delete($vid): int
	{
		// core 12 dropped this constant and core 11 loads it after this file
		defined('SAVED_DELETED') || define('SAVED_DELETED', 3);
		$vocabulary = anachron_taxonomy_vocabulary_by_vid($vid);
		if ($vocabulary === null) {
			return SAVED_DELETED;
		}
		$machine = $vocabulary->id();
		$object = anachron_taxonomy_vocabulary_object($vocabulary);
		$storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
		$storage->delete($storage->loadByProperties(['vid' => $machine]));
		$vocabulary->delete();
		field_attach_delete_bundle('taxonomy_term', $machine);
		foreach (FieldConfig::loadMultiple() as $field) {
			$settings = $field->getSettings();
			if (
				($settings['target_type'] ?? null) !== 'taxonomy_term' ||
				!isset($settings['handler_settings']['target_bundles'][$machine])
			) {
				continue;
			}
			unset($settings['handler_settings']['target_bundles'][$machine]);
			if ($settings['handler_settings']['target_bundles'] === []) {
				$field->delete();
				continue;
			}
			$field->setSettings($settings);
			$field->save();
		}
		module_invoke_all('taxonomy_vocabulary_delete', $object);
		return SAVED_DELETED;
	}
}

if (!function_exists('taxonomy_term_save')) {
	/**
	 * Saves a taxonomy term, as Drupal 7's taxonomy_term_save() did.
	 *
	 * The parent list replaces the stored parents. A new term with no parent list becomes a root
	 * term, as Drupal 7 made it. A term ID that matches no term saves nothing and answers false.
	 *
	 * @param object $term
	 *   Keys: name, vid or vocabulary_machine_name, description, format, weight, parent, and tid
	 *   when it exists.
	 *
	 * @return int|false
	 *   SAVED_NEW (1), SAVED_UPDATED (2), or false.
	 */
	function taxonomy_term_save(object $term): int|false
	{
		if ($term instanceof LegacyEntity) {
			return $term->save();
		}
		$term->name = trim((string) $term->name);
		$machine = $term->vocabulary_machine_name ?? null;
		if ($machine === null && isset($term->vid)) {
			$machine = anachron_taxonomy_vocabulary_by_vid($term->vid)?->id();
		}
		$storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
		$entity = empty($term->tid) ? null : $storage->load($term->tid);
		if (!empty($term->tid) && $entity === null) {
			return false;
		}
		if ($entity === null) {
			if ($machine === null) {
				throw new InvalidArgumentException(
					'taxonomy_term_save(): the term names no vocabulary.',
				);
			}
			$entity = Term::create(['vid' => $machine]);
		}
		$entity->set('name', $term->name);
		$entity->set('description', [
			'value' => (string) ($term->description ?? ''),
			'format' => $term->format ?? null,
		]);
		$entity->set('weight', (int) ($term->weight ?? 0));
		anachron_d7_set_fields($entity, get_object_vars($term), [
			'tid',
			'vid',
			'vocabulary_machine_name',
			'original',
			'parent',
			'name',
			'description',
			'format',
			'weight',
		]);
		$parents = null;
		if (isset($term->parent)) {
			$parents = is_array($term->parent) ? $term->parent : [$term->parent];
		} elseif ($entity->isNew()) {
			$parents = [0];
		}
		if ($parents !== null) {
			$ids = [];
			foreach ($parents as $parent) {
				foreach (is_array($parent) ? $parent : [$parent] as $tid) {
					if ((int) $tid !== 0) {
						$ids[] = ['target_id' => $tid];
					}
				}
			}
			$entity->set('parent', $ids);
		}
		$new = $entity->isNew();
		$entity->save();
		$term->tid = $entity->id();
		$term->vocabulary_machine_name = $entity->bundle();
		return $new ? SAVED_NEW : SAVED_UPDATED;
	}
}

if (!function_exists('taxonomy_get_parents_all')) {
	/**
	 * Lists a term and all its ancestors, as Drupal 7's taxonomy_get_parents_all() did.
	 *
	 * The term comes first. Drupal 11 walks the parents breadth first, so the order differs from
	 * Drupal 7 when a term has more than one parent.
	 *
	 * @param int|string $tid
	 *   The term ID.
	 *
	 * @return list<\Drupflare\Anachron\Drupal\Entity\WrappedContentEntity>
	 *   The term first, then its ancestors.
	 */
	function taxonomy_get_parents_all($tid): array
	{
		$storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
		assert($storage instanceof TermStorageInterface);
		return array_values(
			array_map(
				static fn(TermInterface $term) => new WrappedContentEntity($term),
				$storage->loadAllParents($tid),
			),
		);
	}
}

if (!function_exists('taxonomy_get_children')) {
	/**
	 * Lists the child terms of a term, as Drupal 7's taxonomy_get_children() did.
	 *
	 * Drupal 11 orders children with its own rules, not by Drupal 7's weight and name order.
	 *
	 * @param int|string $tid
	 *   The parent term ID.
	 * @param int $vid
	 *   Keeps only children in this vocabulary, or every vocabulary when 0.
	 *
	 * @return array<int|string, \Drupflare\Anachron\Drupal\Entity\WrappedContentEntity>
	 *   Keyed by term ID.
	 */
	function taxonomy_get_children($tid, $vid = 0): array
	{
		if (!$tid) {
			return [];
		}
		$storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
		assert($storage instanceof TermStorageInterface);
		$children = $storage->loadChildren($tid);
		if ($vid) {
			$machine = anachron_taxonomy_vocabulary_by_vid($vid)?->id();
			$children = array_filter(
				$children,
				static fn(TermInterface $term) => $term->bundle() === $machine,
			);
		}
		return array_map(
			static fn(TermInterface $term) => new WrappedContentEntity($term),
			$children,
		);
	}
}

if (!function_exists('taxonomy_term_delete')) {
	/**
	 * Deletes a term and the children that would be left with no parent, as Drupal 7 did.
	 *
	 * A child with more than one parent is kept.
	 *
	 * @return int
	 *   SAVED_DELETED, which is 3.
	 */
	function taxonomy_term_delete($tid)
	{
		$storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
		$tids = [$tid];
		while ($tids !== []) {
			$orphans = [];
			foreach ($tids as $current) {
				foreach ($storage->loadChildren($current) as $child) {
					if (count($storage->loadParents($child->id())) === 1) {
						$orphans[] = $child->id();
					}
				}
				$term = $storage->load($current);
				if ($term !== null) {
					$term->delete();
				}
			}
			$tids = $orphans;
		}
		// saved_deleted; the constant is only defined once common.inc is loaded
		return 3;
	}
}

if (!function_exists('taxonomy_term_uri')) {
	/**
	 * Returns the URI of a term, as Drupal 7's taxonomy_term_uri() did.
	 *
	 * @return array{path: string}
	 *   The path of the term.
	 */
	function taxonomy_term_uri($term)
	{
		$entity = anachron_d7_entity_of($term);
		return ['path' => 'taxonomy/term/' . ($entity?->id() ?? $term->tid)];
	}
}

if (!function_exists('taxonomy_term_edit_access')) {
	/**
	 * Checks edit access to a term, as Drupal 7's taxonomy_term_edit_access() did.
	 *
	 * Drupal 11 names the permission after the vocabulary's machine name. A value with no entity
	 * behind it gets only the administer permission, so it is denied by default.
	 */
	function taxonomy_term_edit_access($term): bool
	{
		$entity = anachron_d7_entity_of($term);
		$can_edit = $entity !== null && user_access('edit terms in ' . $entity->bundle());
		return $can_edit || user_access('administer taxonomy');
	}
}

if (!function_exists('taxonomy_term_show')) {
	/**
	 * Builds the term detail page, as Drupal 7's taxonomy_term_show() did.
	 *
	 * Returns the full view mode render array of the term. Drupal 7 keyed it by term ID inside a
	 * view_multiple build; that wrapper is not built here.
	 */
	function taxonomy_term_show($term)
	{
		return \Drupal::entityTypeManager()
			->getViewBuilder('taxonomy_term')
			->view(anachron_d7_entity_of($term), 'full');
	}
}

if (!function_exists('taxonomy_select_nodes')) {
	/**
	 * Lists the node IDs tagged with a term, as Drupal 7's taxonomy_select_nodes() did.
	 *
	 * Drupal 11 keeps no taxonomy index, so this queries every entity reference field on nodes that
	 * targets taxonomy terms. With the pager on, the query registers a pager of the given limit, or 10
	 * per page when there is none, as Drupal 7's default did. The caller renders the pager element.
	 *
	 * @return list<int|string>
	 *   The node IDs.
	 */
	function taxonomy_select_nodes($tid, $pager = true, $limit = false, $order = null)
	{
		$order ??= ['t.sticky' => 'DESC', 't.created' => 'DESC'];
		if (!variable_get('taxonomy_maintain_index_table', true)) {
			return [];
		}
		$fields = [];
		$storages = \Drupal::entityTypeManager()
			->getStorage('field_storage_config')
			->loadByProperties([
				'entity_type' => 'node',
				'type' => 'entity_reference',
			]);
		foreach ($storages as $storage) {
			if ($storage->getSetting('target_type') === 'taxonomy_term') {
				$fields[] = $storage->getName();
			}
		}
		if ($fields === []) {
			return [];
		}
		$query = \Drupal::entityQuery('node')->accessCheck(true);
		$any = $query->orConditionGroup();
		foreach ($fields as $field) {
			$any->condition("$field.target_id", $tid);
		}
		$query->condition($any);
		foreach ($order as $field => $direction) {
			$query->sort(preg_replace('/^t\./', '', $field), $direction);
		}
		if ($pager) {
			$query->pager($limit === false ? 10 : (int) $limit);
		} elseif ($limit !== false) {
			$query->range(0, (int) $limit);
		}
		return array_values($query->execute());
	}
}

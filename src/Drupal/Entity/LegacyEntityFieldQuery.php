<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Entity;

use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * Drupal 7's EntityFieldQuery, built over a Drupal 11 entity query.
 *
 * Conditions are recorded as Drupal 7 code adds them and built into the query by execute(), after
 * the Drupal 7 `entity_query` alter has run, so the alter sees and can add to them. A condition
 * Drupal 11 cannot express is recorded as refused and the query answers nothing, never everything.
 */
final class LegacyEntityFieldQuery
{
	private const OPT_OUT_TAG = 'DANGEROUS_ACCESS_CHECK_OPT_OUT';
	private const ENTITY_KEYS = [
		'bundle' => 'bundle',
		'entity_id' => 'id',
		'revision_id' => 'revision',
	];
	// drupal 7 named an entity reference's column by the entity type; drupal 11 calls it target_id
	private const REFERENCE_COLUMNS = ['tid', 'nid', 'uid', 'fid', 'vid'];

	private bool $refusedFlag = false;

	// public and shaped as drupal 7 had them, which entity_query alters read and write
	/** @var array<string, array{value: mixed, operator: mixed}> */
	public array $entityConditions = [];
	/** @var list<array<string, mixed>> */
	public array $fieldConditions = [];
	/** @var list<array{column: string, value: mixed, operator: mixed}> */
	public array $propertyConditions = [];
	/** @var list<array{type: string, specifier: mixed, direction: string}> */
	public array $order = [];
	/** @var array<string, string> */
	public array $tags = [];
	/** @var array<string, mixed> */
	public array $metaData = [];
	/** @var array{start?: ?int, length?: ?int} */
	public array $range = [];
	/** @var array{limit?: int, element?: int} */
	public array $pager = [];
	public bool $count = false;

	/**
	 * Adds a condition on the entity itself: `entity_type`, `bundle`, `entity_id` or `revision_id`.
	 */
	public function entityCondition(string $name, mixed $value, mixed $operator = null): self
	{
		if ($name === 'entity_type' || isset(self::ENTITY_KEYS[$name])) {
			$this->entityConditions[$name] = ['value' => $value, 'operator' => $operator];
		} else {
			$this->refuse("entityCondition('$name')");
		}
		return $this;
	}

	/**
	 * Adds a condition on a base property, such as `status` or `uid`.
	 */
	public function propertyCondition(string $column, mixed $value, mixed $operator = null): self
	{
		$this->propertyConditions[] = [
			'column' => $column,
			'value' => $value,
			'operator' => $operator,
		];
		return $this;
	}

	/**
	 * Adds a condition on a field's column. Without one, the field's main property is used.
	 */
	public function fieldCondition(
		string $field,
		?string $column = null,
		mixed $value = null,
		mixed $operator = null,
		mixed $deltaGroup = null,
		?string $language = null,
	): self {
		if ($deltaGroup !== null) {
			$this->refuse("fieldCondition('$field') with a delta group");
			return $this;
		}
		$this->fieldConditions[] = [
			'field' => $this->field($field),
			'column' => $column,
			'value' => $value,
			'operator' => $operator,
			'delta_group' => null,
			'language_group' => $language,
		];
		return $this;
	}

	public function propertyOrderBy(string $column, string $direction = 'ASC'): self
	{
		$this->order[] = [
			'type' => 'Property',
			'specifier' => $column,
			'direction' => $direction,
		];
		return $this;
	}

	public function fieldOrderBy(string $field, string $column, string $direction = 'ASC'): self
	{
		$this->order[] = [
			'type' => 'Field',
			'specifier' => ['field' => $this->field($field), 'column' => $column],
			'direction' => $direction,
		];
		return $this;
	}

	public function range(?int $start = null, ?int $length = null): self
	{
		$this->range = ['start' => $start, 'length' => $length];
		return $this;
	}

	public function pager(int $limit = 10, int $element = 0): self
	{
		$this->pager = ['limit' => $limit, 'element' => $element];
		return $this;
	}

	public function count(): self
	{
		$this->count = true;
		return $this;
	}

	public function addTag(string $tag): self
	{
		$this->tags[$tag] = $tag;
		return $this;
	}

	public function addMetaData(string $key, mixed $value): self
	{
		$this->metaData[$key] = $value;
		return $this;
	}

	// drupal 7 used this to set the cache age of the result, which the query has no equivalent for
	public function age(int $age): self
	{
		return $this;
	}

	public function deleted(bool $deleted = false): self
	{
		if ($deleted) {
			$this->refuse('deleted(true): drupal 11 has no deleted field data');
		}
		return $this;
	}

	/**
	 * Runs the query and returns the ids, keyed by entity type, or the count.
	 *
	 * @return array<string, array<int|string, object>>|int
	 *   The entities of the one type, each as an object with its id key, or the count.
	 */
	public function execute(): array|int
	{
		$alterable = $this;
		\Drupal::moduleHandler()->alter('entity_query', $alterable);

		$empty = $this->count ? 0 : [];
		$type = $this->entityConditions['entity_type']['value'] ?? null;
		if ($type === null) {
			$this->refuse('execute() without entityCondition(entity_type)');
		}
		$manager = \Drupal::entityTypeManager();
		if ($type !== null && !$manager->hasDefinition((string) $type)) {
			$this->refuse("$type is not a Drupal 11 entity type here");
		}
		if ($this->refusedFlag) {
			return $empty;
		}

		$type = (string) $type;
		$definition = $manager->getDefinition($type);
		$checked = $type === 'node' && !in_array(self::OPT_OUT_TAG, $this->tags, true);
		$query = \Drupal::entityQuery($type)->accessCheck($checked);

		foreach ($this->entityConditions as $name => $condition) {
			if ($name === 'entity_type') {
				continue;
			}
			$key = $definition->getKey(self::ENTITY_KEYS[$name]);
			if ($key === '' || $key === null) {
				$this->refuse("entityCondition('$name') for $type, which has no such key");
				continue;
			}
			$query->condition($key, $condition['value'], $condition['operator']);
		}

		$storages = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions($type);
		foreach ($this->propertyConditions as $condition) {
			$property = $this->property($storages, $type, $condition['column'], null);
			if ($property !== null) {
				$query->condition($property, $condition['value'], $condition['operator']);
			}
		}
		foreach ($this->fieldConditions as $condition) {
			$name = $condition['field']['field_name'];
			$property = $this->property($storages, $type, $name, $condition['column']);
			if ($property === null) {
				continue;
			}
			$query->condition($property, $condition['value'], $condition['operator']);
			// drupal 7 'und' matched the one language of a single-language site; a named one is the entity's
			$language = $condition['language_group'];
			if ($language !== null && $language !== 'und') {
				$query->condition('langcode', $language);
			}
		}

		foreach ($this->order as $order) {
			$specifier = $order['specifier'];
			[$name, $column] =
				$order['type'] === 'Field'
					? [$specifier['field']['field_name'], $specifier['column']]
					: [$specifier, null];
			$property = $this->property($storages, $type, $name, $column);
			if ($property !== null) {
				$query->sort($property, $order['direction']);
			}
		}
		foreach ($this->tags as $tag) {
			$query->addTag($tag);
		}
		foreach ($this->metaData as $key => $value) {
			$query->addMetaData($key, $value);
		}
		if ($this->refusedFlag) {
			return $empty;
		}
		if ($this->range !== []) {
			$query->range($this->range['start'] ?? null, $this->range['length'] ?? null);
		}
		if ($this->pager !== []) {
			$query->pager($this->pager['limit'], $this->pager['element']);
		}
		$query->addMetaData('entity_field_query', $this);
		if ($this->count) {
			$query->count();
		}

		$result = $query->execute();
		if ($this->count) {
			return (int) $result;
		}
		$found = [];
		foreach ($result as $id) {
			$found[$id] = (object) [$definition->getKey('id') => $id];
		}
		return $found === [] ? [] : [$type => $found];
	}

	/**
	 * Describes a field as Drupal 7 stored it on the query, with at least its name.
	 *
	 * @return array<string, mixed>
	 */
	private function field(string $name): array
	{
		$info = \Drupal::hasContainer() ? field_info_field($name) : null;
		return ($info ?? []) + ['field_name' => $name];
	}

	/**
	 * Names the Drupal 11 field, or field.column, a Drupal 7 name and column stand for.
	 *
	 * A name with no column is left to Drupal 11, which matches the field's main property.
	 *
	 * @param array<string, FieldStorageDefinitionInterface> $storages
	 */
	private function property(array $storages, string $type, string $name, ?string $column): ?string
	{
		$storage = $storages[$name] ?? null;
		if ($storage === null) {
			$this->refuse("'$name', which $type does not have");
			return null;
		}
		if ($column === null) {
			return $name;
		}
		$properties = $storage->getPropertyDefinitions();
		if (isset($properties[$column])) {
			return "$name.$column";
		}
		if (in_array($column, self::REFERENCE_COLUMNS, true) && isset($properties['target_id'])) {
			return "$name.target_id";
		}
		$this->refuse("column '$column' of '$name', which it does not have");
		return null;
	}

	private function refuse(string $detail): void
	{
		$this->refusedFlag = true;
		CompatibilityRecord::note(
			'EntityFieldQuery',
			CompatibilityRecord::REFUSED,
			"$detail; nothing returned",
		);
	}
}

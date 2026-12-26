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
	private ?string $entityType = null;
	/** @var list<array{string, mixed, mixed}> */
	private array $entityConditions = [];
	/** @var list<array{string, ?string, mixed, mixed, ?string}> */
	private array $fieldConditions = [];
	/** @var list<array{string, ?string, string}> */
	private array $orders = [];
	/** @var list<string> */
	private array $tags = [];
	/** @var array<string, mixed> */
	private array $metaData = [];
	private ?array $range = null;
	private ?array $pager = null;
	private bool $count = false;

	/**
	 * Adds a condition on the entity itself: `entity_type`, `bundle`, `entity_id` or `revision_id`.
	 */
	public function entityCondition(string $name, mixed $value, mixed $operator = null): self
	{
		if ($name === 'entity_type') {
			$this->entityType = (string) $value;
		} elseif (isset(self::ENTITY_KEYS[$name])) {
			$this->entityConditions[] = [$name, $value, $operator];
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
		$this->fieldConditions[] = [$column, null, $value, $operator, null];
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
		$this->fieldConditions[] = [$field, $column, $value, $operator, $language];
		return $this;
	}

	public function propertyOrderBy(string $column, string $direction = 'ASC'): self
	{
		$this->orders[] = [$column, null, $direction];
		return $this;
	}

	public function fieldOrderBy(string $field, string $column, string $direction = 'ASC'): self
	{
		$this->orders[] = [$field, $column, $direction];
		return $this;
	}

	public function range(?int $start = null, ?int $length = null): self
	{
		$this->range = [$start, $length];
		return $this;
	}

	public function pager(int $limit = 10, int $element = 0): self
	{
		$this->pager = [$limit, $element];
		return $this;
	}

	public function count(): self
	{
		$this->count = true;
		return $this;
	}

	public function addTag(string $tag): self
	{
		$this->tags[] = $tag;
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
		if ($this->entityType === null) {
			$this->refuse('execute() without entityCondition(entity_type)');
		}
		$manager = \Drupal::entityTypeManager();
		if ($this->entityType !== null && !$manager->hasDefinition($this->entityType)) {
			$this->refuse("{$this->entityType} is not a Drupal 11 entity type here");
		}
		if ($this->refusedFlag) {
			return $empty;
		}

		$type = $this->entityType;
		$definition = $manager->getDefinition($type);
		$checked = $type === 'node' && !in_array(self::OPT_OUT_TAG, $this->tags, true);
		$query = \Drupal::entityQuery($type)->accessCheck($checked);

		foreach ($this->entityConditions as [$name, $value, $operator]) {
			$key = $definition->getKey(self::ENTITY_KEYS[$name]);
			if ($key === '' || $key === null) {
				$this->refuse("entityCondition('$name') for $type, which has no such key");
				continue;
			}
			$query->condition($key, $value, $operator);
		}

		$storages = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions($type);
		foreach ($this->fieldConditions as [$name, $column, $value, $operator, $language]) {
			$property = $this->property($storages, $type, $name, $column);
			if ($property === null) {
				continue;
			}
			$query->condition($property, $value, $operator);
			// drupal 7 'und' matched the one language of a single-language site; a named one is the entity's
			if ($language !== null && $language !== 'und') {
				$query->condition('langcode', $language);
			}
		}

		foreach ($this->orders as [$name, $column, $direction]) {
			$property = $this->property($storages, $type, $name, $column);
			if ($property !== null) {
				$query->sort($property, $direction);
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
		if ($this->range !== null) {
			$query->range(...$this->range);
		}
		if ($this->pager !== null) {
			$query->pager(...$this->pager);
		}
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

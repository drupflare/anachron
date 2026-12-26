<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldItemListInterface;

/**
 * A Drupal 7 shaped view of a Drupal 11 content entity, for the Drupal 7 code that is handed one.
 *
 * Drupal 7 code reads `$node->title` as a string and `$node->body['und'][0]['value']` as an array.
 * A Drupal 11 entity answers both with a field item list. This view answers single-valued base
 * fields with their main property, configurable and multi-valued fields with the Drupal 7 array
 * (keyed by language, then delta), and keeps any other property, such as `$node->path['pathauto']`,
 * in an overlay. A write to a field goes to the entity. An array edited in place reaches the entity
 * at `commit()`. Method calls go to the entity. It is a `stdClass`, because Drupal 7 modules type
 * their entity parameters that way (`pathauto_file_update_alias(stdClass $file)`).
 */
final class LegacyEntity extends \stdClass
{
	private const NO_LANGUAGE = 'und';

	/**
	 * @var array<string, mixed>
	 */
	private array $overlay = [];

	public function __construct(private readonly ContentEntityInterface $entity) {}

	public static function wrap(mixed $value): mixed
	{
		return $value instanceof ContentEntityInterface ? new self($value) : $value;
	}

	/**
	 * The Drupal 11 entity behind a view, holding what was edited in place; anything else as it was.
	 */
	public static function unwrap(mixed $value): mixed
	{
		if (!($value instanceof self)) {
			return $value;
		}
		$value->commit();
		return $value->entity;
	}

	// declared, since entity api's entity_save() asks method_exists() before it saves
	public function save(): mixed
	{
		return self::unwrap($this)->save();
	}

	public function delete(): void
	{
		$this->entity->delete();
	}

	// a clone in drupal 7 was a copy of the values, not a second handle on the same entity
	public function __clone()
	{
		$this->entity = clone $this->entity;
	}

	public function getEntity(): ContentEntityInterface
	{
		return $this->entity;
	}

	public function &__get(string $name): mixed
	{
		if (!array_key_exists($name, $this->overlay)) {
			$value = $this->read($name);
			// an array or a wrapped entity is edited in place, so each read answers the same one
			if (!is_array($value) && !($value instanceof self)) {
				return $value;
			}
			$this->overlay[$name] = $value;
		}
		return $this->overlay[$name];
	}

	public function __set(string $name, mixed $value): void
	{
		if ($this->isField($name)) {
			$this->entity->set($name, self::toFieldValue($value));
			unset($this->overlay[$name]);
			return;
		}
		$this->overlay[$name] = $value;
	}

	public function __isset(string $name): bool
	{
		if (array_key_exists($name, $this->overlay)) {
			return $this->overlay[$name] !== null;
		}
		return $this->read($name) !== null;
	}

	public function __unset(string $name): void
	{
		unset($this->overlay[$name]);
		if ($this->isField($name)) {
			$this->entity->set($name, []);
		}
	}

	/**
	 * @param array<int, mixed> $arguments
	 */
	public function __call(string $method, array $arguments): mixed
	{
		return $this->entity->$method(...array_map(self::unwrap(...), $arguments));
	}

	/**
	 * Writes the field arrays that were edited in place back to the entity.
	 */
	public function commit(): void
	{
		foreach ($this->overlay as $name => $value) {
			if (is_array($value) && $this->isField((string) $name) && $name !== 'path') {
				$this->entity->set((string) $name, self::toFieldValue($value));
			}
		}
	}

	private function isField(string $name): bool
	{
		return $name !== 'path' && $this->entity->hasField($name);
	}

	private function read(string $name): mixed
	{
		switch ($name) {
			case 'is_new':
				return $this->entity->isNew();
			case 'original':
				return self::wrap($this->entity->getOriginal());
			case 'path':
				$items = $this->entity->hasField('path') ? $this->entity->get('path') : null;
				return $items === null || $items->isEmpty() ? [] : $items->first()->getValue();
		}
		if (!$this->entity->hasField($name)) {
			return null;
		}
		$items = $this->entity->get($name);
		$definition = $items->getFieldDefinition();
		$storage = $definition->getFieldStorageDefinition();
		if (!$storage->isBaseField() || $storage->getCardinality() !== 1) {
			return $items->isEmpty() ? [] : [self::NO_LANGUAGE => $items->getValue()];
		}
		return self::mainValue($items);
	}

	private static function mainValue(FieldItemListInterface $items): mixed
	{
		$first = $items->first();
		if ($first === null) {
			return null;
		}
		$main = $items->getFieldDefinition()->getFieldStorageDefinition()->getMainPropertyName();
		$values = $first->getValue();
		return $main !== null ? $values[$main] ?? null : $values;
	}

	/**
	 * @return mixed
	 *   A list of property arrays for a Drupal 7 array, anything else as it was.
	 */
	private static function toFieldValue(mixed $value): mixed
	{
		if (is_array($value) && $value !== [] && !array_is_list($value)) {
			$first = reset($value);
			if (is_array($first)) {
				return $first;
			}
		}
		return $value;
	}
}

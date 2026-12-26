<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * Moves field values between the plain object a Drupal 7 controller loads and saves and the field
 * tables Drupal 11 keeps for the type.
 *
 * A declared type has no Drupal 11 language key, so a field holds one language: `und` when the
 * object has it, otherwise the first one.
 */
final class DeclaredFields
{
	private const ALIASES = ['taxonomy_term' => 'tid', 'file' => 'fid', 'node' => 'nid'];

	/**
	 * Returns the storage of a type that has field tables, or null.
	 */
	public static function storage(string $type): ?DeclaredStorage
	{
		$manager = \Drupal::entityTypeManager();
		if ($manager->getDefinition($type, false)?->get(LegacyEntityTypes::MARK) !== true) {
			return null;
		}
		$storage = $manager->getStorage($type);
		return $storage instanceof DeclaredStorage ? $storage : null;
	}

	/**
	 * Builds the Drupal 11 entity that holds an object's field values; anything that is not the
	 * object of a declared type comes back as it was.
	 */
	public static function entity(string $type, mixed $object): mixed
	{
		$storage =
			is_object($object) && !($object instanceof EntityInterface)
				? self::storage($type)
				: null;
		if ($storage === null) {
			return $object;
		}
		$keys = self::keys($storage->getEntityType(), $object);
		$saved = isset($keys[$storage->getEntityType()->getKey('id')]);
		$entity = $storage->holder($keys);
		foreach (self::fields($entity) as $name => $definition) {
			if (property_exists($object, $name)) {
				$entity->set($name, self::items($definition, $object->$name));
			} elseif ($saved) {
				$entity->set($name, []);
			}
		}
		$entity->enforceIsNew(!$saved);
		return $entity;
	}

	/**
	 * Sets each field of each object to its stored values, as Drupal 7's field_attach_load() did.
	 *
	 * @param array<mixed> $objects
	 *
	 * @return bool
	 *   False when the type has no field tables.
	 */
	public static function load(string $type, array $objects): bool
	{
		$storage = self::storage($type);
		if ($storage === null) {
			return false;
		}
		$definition = $storage->getEntityType();
		$key = $definition->getKey('id');
		$bundles = [];
		foreach ($objects as $object) {
			if (!empty($object->$key)) {
				$bundles[$object->$key] = self::bundle($definition, $object);
			}
		}
		if ($bundles === []) {
			return true;
		}
		$values = $storage->readFields($bundles);
		foreach ($objects as $object) {
			if (empty($object->$key)) {
				continue;
			}
			$id = $object->$key;
			$empty = $storage->holder(self::keys($definition, $object));
			foreach (self::fields($empty) as $name => $field) {
				$items = $values[$id][$name][LanguageInterface::LANGCODE_DEFAULT] ?? [];
				$object->$name = self::legacy($field, $items);
			}
		}
		return true;
	}

	/**
	 * Writes the fields an object carries; a field it does not carry keeps what is stored.
	 *
	 * @return bool
	 *   False when the type has no field tables.
	 */
	public static function write(string $type, object $object, bool $update): bool
	{
		$storage = self::storage($type);
		if ($storage === null) {
			return false;
		}
		$definition = $storage->getEntityType();
		$key = $definition->getKey('id');
		if (empty($object->$key)) {
			return true;
		}
		$entity = self::entity($type, $object);
		$names = array_values(
			array_filter(
				array_keys(self::fields($entity)),
				static fn(string $name): bool => property_exists($object, $name),
			),
		);
		if ($names === []) {
			return true;
		}
		if ($update) {
			$values = $storage->readFields([$object->$key => $entity->bundle()]);
			$stored = $storage->holder(self::keys($definition, $object));
			foreach ($names as $name) {
				$items = $values[$object->$key][$name][LanguageInterface::LANGCODE_DEFAULT] ?? [];
				$stored->set($name, array_values($items));
			}
			$entity->setOriginal($stored);
		}
		$entity->enforceIsNew(!$update);
		$storage->writeFields($entity, $names, $update);
		return true;
	}

	/**
	 * @return bool
	 *   False when the type has no field tables.
	 */
	public static function delete(string $type, object $object): bool
	{
		$storage = self::storage($type);
		if ($storage === null) {
			return false;
		}
		if (!empty($object->{$storage->getEntityType()->getKey('id')})) {
			$storage->dropFields(self::entity($type, $object));
		}
		return true;
	}

	/**
	 * Writes an entity's field values onto the object it was built from.
	 */
	public static function copy(ContentEntityInterface $entity, object $object): void
	{
		foreach (self::fields($entity) as $name => $definition) {
			$object->$name = self::legacy($definition, $entity->get($name)->getValue());
		}
	}

	/**
	 * @return array<string, int|string>
	 */
	private static function keys(EntityTypeInterface $type, object $object): array
	{
		$keys = [];
		$id = $type->getKey('id');
		if (!empty($object->$id)) {
			$keys[$id] = (int) $object->$id;
		}
		if ($type->hasKey('bundle')) {
			$keys[$type->getKey('bundle')] = self::bundle($type, $object);
		}
		return $keys;
	}

	private static function bundle(EntityTypeInterface $type, object $object): string
	{
		$key = $type->getKey('bundle');
		$bundle = $key ? (string) ($object->$key ?? '') : '';
		return $bundle !== '' ? $bundle : (string) $type->id();
	}

	/**
	 * @return array<string, FieldDefinitionInterface>
	 */
	private static function fields(ContentEntityInterface $entity): array
	{
		return array_filter(
			$entity->getFieldDefinitions(),
			static fn(FieldDefinitionInterface $field): bool => !$field
				->getFieldStorageDefinition()
				->isBaseField(),
		);
	}

	/**
	 * Turns a Drupal 7 field array into the item list Drupal 11 takes.
	 */
	public static function items(FieldDefinitionInterface $field, mixed $value): mixed
	{
		if (!is_array($value) || $value === []) {
			return [];
		}
		if (is_string(array_key_first($value)) && is_array(reset($value))) {
			if (count($value) > 1) {
				CompatibilityRecord::note(
					'field_attach_update()',
					CompatibilityRecord::REFUSED,
					"only one language of {$field->getName()} is stored for a declared type",
				);
			}
			$value = $value[LANGUAGE_NONE] ?? reset($value);
		}
		if ($field->getType() === 'link') {
			return array_map(self::link(...), $value);
		}
		if (in_array($field->getType(), ['datetime', 'daterange'], true)) {
			return array_map(self::date(...), $value);
		}
		if ($field->getFieldStorageDefinition()->getMainPropertyName() !== 'target_id') {
			return $value;
		}
		foreach ($value as &$item) {
			if (is_array($item) && !isset($item['target_id'])) {
				$item['target_id'] = $item['tid'] ?? ($item['fid'] ?? ($item['nid'] ?? null));
			}
		}
		return $value;
	}

	/**
	 * Gives a Drupal 7 link item, which has a url and attributes, the uri Drupal 11 takes.
	 */
	private static function link(mixed $item): mixed
	{
		if (!is_array($item) || !isset($item['url']) || isset($item['uri'])) {
			return $item;
		}
		$url = (string) $item['url'];
		$item['uri'] = match (true) {
			$url === '' || $url === '<front>' => 'internal:/',
			parse_url($url, PHP_URL_SCHEME) !== null => $url,
			in_array($url[0], ['/', '?', '#'], true) => "internal:$url",
			str_starts_with($url, 'www.') => "http://$url",
			default => "internal:/$url",
		};
		$attributes = $item['attributes'] ?? [];
		if (is_string($attributes)) {
			$attributes = (array) unserialize($attributes, ['allowed_classes' => false]);
		}
		$item['options'] = ['attributes' => $attributes];
		return $item;
	}

	/**
	 * Gives a Drupal 7 date item, a timestamp or a spaced date, the string Drupal 11 stores.
	 */
	private static function date(mixed $item): mixed
	{
		if (!is_array($item)) {
			return $item;
		}
		foreach (['value' => 'value', 'value2' => 'end_value'] as $from => $to) {
			$value = $item[$from] ?? null;
			if ($value !== null && $value !== '') {
				$item[$to] = is_numeric($value)
					? gmdate('Y-m-d\TH:i:s', (int) $value)
					: str_replace(' ', 'T', substr((string) $value, 0, 19));
			}
		}
		return $item;
	}

	/**
	 * @param array<int, array<string, mixed>> $items
	 *
	 * @return array<string, list<array<string, mixed>>>
	 */
	private static function legacy(FieldDefinitionInterface $field, array $items): array
	{
		if ($items === []) {
			return [];
		}
		$target = (string) $field->getFieldStorageDefinition()->getSetting('target_type');
		$alias = self::ALIASES[$target] ?? null;
		if ($alias !== null) {
			foreach ($items as &$item) {
				$item[$alias] = $item['target_id'] ?? null;
			}
		}
		return [LANGUAGE_NONE => array_values($items)];
	}
}

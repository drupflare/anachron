<?php

declare(strict_types=1);

use Drupal\field\Entity\FieldConfig;
use Drupal\field\FieldConfigInterface;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\FieldStorageConfigInterface;
use Drupflare\Anachron\Drupal\Field\LegacyFieldIds;
use Drupflare\Anachron\Drupal\Field\LegacyFieldInstance;
use Drupflare\Anachron\Drupal\Field\LegacyFieldTypes;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * @param array{
 *   field_name: string,
 *   type: string
 * } $field
 */
function field_create_field(array $field): FieldStorageConfigInterface
{
	$field_type_manager = \Drupal::service('plugin.manager.field.field_type');
	$info = $field_type_manager->getDefinitions();
	if ($field['type'] === 'taxonomy_term_reference') {
		$field['settings']['target_type'] = 'taxonomy_term';
	}
	// a type the module declares itself wins over the core type of another name
	$field['type'] = isset($info["retrofit_field:$field[type]"])
		? "retrofit_field:$field[type]"
		: match ($field['type']) {
			'date', 'datestamp' => 'datetime',
			'link_field' => 'link',
			'list_boolean' => 'boolean',
			'list_text' => 'list_string',
			'number_decimal' => 'decimal',
			'number_float' => 'float',
			'number_integer' => 'integer',
			'taxonomy_term_reference' => 'entity_reference',
			default => $field['type'],
		};
	$field_storage = FieldStorageConfig::create($field + ['entity_type' => 'node']);
	$field_storage->save();
	module_invoke_all('field_create_field', anachron_legacy_field($field_storage));
	return $field_storage;
}

/**
 * @param array{
 *   field_name: string,
 *   entity_type: string,
 *   bundle: string
 * } $instance
 */
function field_create_instance(array $instance): FieldConfigInterface
{
	$type = \Drupal::entityTypeManager()->getDefinition($instance['entity_type'], false);
	$bundles = $type?->getBundleEntityType();
	// drupal 7 stored an instance for a type or bundle that was not there; drupal 11 throws
	$missing = match (true) {
		$type === null => "entity type {$instance['entity_type']}",
		$bundles !== null &&
			\Drupal::entityTypeManager()->getStorage($bundles)->load($instance['bundle']) === null
			=> "{$instance['entity_type']} bundle {$instance['bundle']}",
		default => null,
	};
	if ($missing !== null) {
		CompatibilityRecord::note(
			'field_create_instance',
			CompatibilityRecord::REFUSED,
			"{$instance['field_name']} not added: $missing does not exist",
		);
		return FieldConfig::create($instance);
	}
	anachron_field_storage_for($instance['entity_type'], $instance['field_name']);
	$field = FieldConfig::create($instance);
	$field->save();
	module_invoke_all('field_create_instance', new LegacyFieldInstance($field));
	return $field;
}

/**
 * Copies a field's storage to another entity type.
 *
 * A Drupal 7 field belongs to no entity type and any instance may use it. A Drupal 11 storage is
 * per entity type, and `field_create_field()` makes it for node. When the instance names another
 * type, its storage is the node one made again for that type.
 */
function anachron_field_storage_for(string $entity_type, string $field_name): void
{
	if (FieldStorageConfig::loadByName($entity_type, $field_name) !== null) {
		return;
	}
	$storages = \Drupal::entityTypeManager()
		->getStorage('field_storage_config')
		->loadByProperties(['field_name' => $field_name]);
	$source = reset($storages);
	if (!($source instanceof FieldStorageConfig)) {
		return;
	}
	$values = $source->toArray();
	unset($values['id'], $values['uuid'], $values['dependencies'], $values['_core']);
	$values['entity_type'] = $entity_type;
	FieldStorageConfig::create($values)->save();
}

/**
 * Answers one field as the array `field_info_fields()` lists, or null when no field has the name.
 *
 * @return array<string, mixed>|null
 */
function field_info_field(string $field_name): ?array
{
	return field_info_fields()[$field_name] ?? null;
}

/**
 * Lists the field types in the Drupal 7 shape; see `LegacyFieldTypes`.
 *
 * @return array<string, mixed>
 */
function field_info_field_types(?string $field_type = null): array
{
	return anachron_legacy_field_types()->fieldTypes($field_type);
}

/**
 * Lists the widget types in the Drupal 7 shape; see `LegacyFieldTypes`.
 *
 * @return array<string, mixed>
 */
function field_info_widget_types(?string $widget_type = null): array
{
	return anachron_legacy_field_types()->widgetTypes($widget_type);
}

/**
 * Lists the formatter types in the Drupal 7 shape; see `LegacyFieldTypes`.
 *
 * @return array<string, mixed>
 */
function field_info_formatter_types(?string $formatter_type = null): array
{
	return anachron_legacy_field_types()->formatterTypes($formatter_type);
}

function anachron_legacy_field_types(): LegacyFieldTypes
{
	return new LegacyFieldTypes(
		\Drupal::service('plugin.manager.field.field_type'),
		\Drupal::service('plugin.manager.field.widget'),
		\Drupal::service('plugin.manager.field.formatter'),
	);
}

/**
 * Reports the instance keys read with no value, since the last reset.
 *
 * @return array{unmapped: array<string, int>}
 */
function anachron_field_instance_gaps(): array
{
	return ['unmapped' => LegacyFieldInstance::unmappedReads()];
}

/**
 * Lists every field the way Drupal 7 did, as arrays keyed by field name.
 *
 * A name used on several entity types lists the bundles of each under its entity type. The keys
 * are the ones a Drupal 7 module reads: `id`, `field_name`, `deleted` (always false), `type`, `module`, `settings`, `cardinality`,
 * `translatable`, `locked`, `indexes`, `columns` and `bundles`. A call made from inside this
 * function's own load answers an empty list, for the reason `field_info_instances()` gives.
 *
 * @return array<string, array<string, mixed>>
 */
function field_info_fields(): array
{
	static $loading = false;
	if ($loading) {
		return [];
	}
	$loading = true;
	try {
		$storages = FieldStorageConfig::loadMultiple();
	} finally {
		$loading = false;
	}
	$fields = [];
	foreach ($storages as $storage) {
		$name = $storage->getName();
		$fields[$name] ??= anachron_legacy_field($storage);
		$fields[$name]['bundles'][$storage->getTargetEntityTypeId()] = array_values(
			$storage->getBundles(),
		);
	}
	return $fields;
}

/**
 * Answers one field storage as the Drupal 7 field array, with no bundles listed.
 *
 * @return array<string, mixed>
 */
function anachron_legacy_field(FieldStorageConfigInterface $storage): array
{
	return [
		'id' => $storage->id(),
		'field_name' => $storage->getName(),
		'deleted' => false,
		'type' => $storage->getType(),
		'module' => $storage->getTypeProvider(),
		'settings' => $storage->getSettings(),
		'cardinality' => $storage->getCardinality(),
		'translatable' => $storage->isTranslatable(),
		'locked' => $storage->isLocked(),
		'indexes' => $storage->getIndexes(),
		'columns' => $storage->getColumns(),
		'bundles' => [],
	];
}

function field_info_instance(
	string $entity_type,
	string $field_name,
	string $bundle_name,
): ?LegacyFieldInstance {
	$instance = FieldConfig::loadByName($entity_type, $bundle_name, $field_name);
	return $instance === null ? null : new LegacyFieldInstance($instance);
}

/**
 * Reads field instances matching Drupal 7 conditions, as a flat list.
 *
 * The conditions are the Drupal 7 instance columns: `id`, `field_id`, `field_name`, `entity_type`,
 * `bundle` and `deleted`. `id` and `field_id` are the integers from `LegacyFieldIds`. A list value
 * matches any of its items, as Drupal 7's query did. Drupal 11 keeps no deleted instances, so
 * `deleted` true answers an empty list. The `data` column holds Drupal 7's serialized instance,
 * which Drupal 11 does not store, so a condition on it answers an empty list. Any other key is
 * refused and recorded.
 *
 * @param array<string, mixed> $params
 *
 * @return list<LegacyFieldInstance>
 */
function field_read_instances(array $params = [], array $include_additional = []): array
{
	$unsupported = array_diff(array_keys($params), [
		'id',
		'field_id',
		'field_name',
		'entity_type',
		'bundle',
		'deleted',
	]);
	if ($unsupported !== []) {
		CompatibilityRecord::note(
			'field_read_instances()',
			CompatibilityRecord::REFUSED,
			'the condition ' .
				implode(', ', $unsupported) .
				' is not read, so the read answers nothing',
		);
		return [];
	}
	if (!empty($params['deleted']) || !empty($include_additional['include_deleted'])) {
		CompatibilityRecord::note(
			'field_read_instances()',
			CompatibilityRecord::CHANGED,
			'deleted instances are not kept, so only live ones are read',
		);
	}
	$wanted = [];
	foreach ($params as $column => $value) {
		$wanted[$column] = array_map(
			static fn(mixed $item): string => $column === 'deleted'
				? (string) (int) (bool) $item
				: (string) $item,
			(array) $value,
		);
	}
	$read = [];
	foreach (FieldConfig::loadMultiple() as $instance) {
		$row = [
			'id' => (string) LegacyFieldIds::instanceId((string) $instance->id()),
			'field_id' => (string) LegacyFieldIds::storageId($instance->getName()),
			'field_name' => $instance->getName(),
			'entity_type' => $instance->getTargetEntityTypeId(),
			'bundle' => $instance->getTargetBundle(),
			'deleted' => '0',
		];
		foreach ($wanted as $column => $items) {
			if (!in_array((string) $row[$column], $items, true)) {
				continue 2;
			}
		}
		$read[] = new LegacyFieldInstance($instance);
	}
	return $read;
}

/**
 * Lists field instances the way Drupal 7 grouped them, each one an array-like `LegacyFieldInstance`.
 *
 * Drupal 11 calls `hook_entity_load` for config entities too, and a Drupal 7 implementation often
 * reads the instances from there, which loads the instances again without end. A call made from
 * inside this function's own load answers an empty list.
 *
 * @return array<mixed>
 *   Keyed by entity type, bundle and field name, with the levels you named left out.
 */
function field_info_instances(?string $entity_type = null, ?string $bundle_name = null): array
{
	static $loading = false;
	if ($loading) {
		return [];
	}
	$loading = true;
	try {
		$instances = FieldConfig::loadMultiple();
	} finally {
		$loading = false;
	}
	$all = [];
	foreach ($instances as $instance) {
		if (
			($entity_type === null || $instance->getTargetEntityTypeId() === $entity_type) &&
			($bundle_name === null || $instance->getTargetBundle() === $bundle_name)
		) {
			$all[$instance->getTargetEntityTypeId()][$instance->getTargetBundle()][
				$instance->getName()
			] = new LegacyFieldInstance($instance);
		}
	}
	if ($entity_type !== null) {
		$all = $all[$entity_type] ?? [];
		return $bundle_name !== null ? $all[$bundle_name] ?? [] : $all;
	}
	return $all;
}

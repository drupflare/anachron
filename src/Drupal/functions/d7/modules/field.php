<?php

/**
 * @file
 * Drupal 7 functions from modules/field.
 */

declare(strict_types=1);

use Drupal\Component\Utility\Xss;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityViewBuilder;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\Field\FieldConfigBase;
use Drupal\Core\Field\FormatterInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\TypedData\OptionsProviderInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\FieldStorageConfigInterface;
use Drupflare\Anachron\Drupal\Entity\DeclaredFields;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupflare\Anachron\Drupal\Field\FieldValidationException;
use Drupflare\Anachron\Drupal\Field\LegacyFieldIds;
use Drupflare\Anachron\Drupal\Field\LegacyFieldInstance;
use Drupflare\Anachron\Php\CompatibilityRecord;

if (!function_exists('field_info_cache_clear')) {
	/**
	 * Clears the cached field definitions, as Drupal 7's field_info_cache_clear() did.
	 */
	function field_info_cache_clear(): void
	{
		\Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
		entity_info_cache_clear();
	}
}

if (!function_exists('field_cache_clear')) {
	/**
	 * Clears the field caches, as Drupal 7's field_cache_clear() did.
	 *
	 * Drupal 7's field data cache bin has no Drupal 11 counterpart, so only the field definitions
	 * are cleared.
	 */
	function field_cache_clear(): void
	{
		field_info_cache_clear();
	}
}

if (!function_exists('_field_info_collate_fields')) {
	/**
	 * Collates the field information, or clears it, as Drupal 7's _field_info_collate_fields() did.
	 *
	 * @param bool $reset
	 *   True to clear the field caches and answer nothing.
	 *
	 * @return array<string, array<mixed>>|null
	 *   The fields keyed by integer ID, the field IDs keyed by name, the instances keyed by entity
	 *   type, bundle and field name, and the extra fields keyed by entity type and bundle.
	 */
	function _field_info_collate_fields($reset = false)
	{
		if ($reset) {
			field_cache_clear();
			return null;
		}
		$fields = [];
		$field_ids = [];
		foreach (field_info_fields() as $name => $field) {
			$id = LegacyFieldIds::storageId($name);
			$fields[$id] = ['id' => $id] + $field;
			$field_ids[$name] = $id;
		}
		$instances = [];
		$extra_fields = [];
		foreach (field_info_bundles() as $entity_type => $bundles) {
			foreach (array_keys($bundles) as $bundle) {
				$instances[$entity_type][$bundle] = field_info_instances($entity_type, $bundle);
				$extra_fields[$entity_type][$bundle] = [
					'form' => field_info_extra_fields($entity_type, $bundle, 'form'),
					'display' => field_info_extra_fields($entity_type, $bundle, 'display'),
				];
			}
		}
		return [
			'fields' => $fields,
			'field_ids' => $field_ids,
			'instances' => $instances,
			'extra_fields' => $extra_fields,
		];
	}
}

if (!function_exists('field_attach_create_bundle')) {
	/**
	 * Notes a new bundle and clears the field caches, as Drupal 7 did.
	 *
	 * Drupal 7 created a field table per bundle in some storage engines. Drupal 11 keeps no
	 * per-bundle field table, so nothing is created. The field_attach_create_bundle hook is not
	 * invoked.
	 */
	function field_attach_create_bundle(string $entity_type, string $bundle): void
	{
		CompatibilityRecord::note(
			'field_attach_create_bundle()',
			CompatibilityRecord::CHANGED,
			"no per-bundle field table on Drupal 11 for $entity_type.$bundle; the hook is not " .
				'invoked',
		);
		field_cache_clear();
	}
}

if (!function_exists('field_info_bundles')) {
	/**
	 * Lists the bundles of an entity type, or of every type, as Drupal 7 did.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 *   Keyed by bundle name when an entity type is given, otherwise by entity type.
	 */
	function field_info_bundles(?string $entity_type = null): array
	{
		$info = \Drupal::service('entity_type.bundle.info');
		$types = \Drupal::entityTypeManager();
		if ($entity_type !== null) {
			return $types->hasDefinition($entity_type) ? $info->getBundleInfo($entity_type) : [];
		}
		$bundles = [];
		foreach ($types->getDefinitions() as $id => $definition) {
			$bundles[$id] = $info->getBundleInfo($id);
		}
		return $bundles;
	}
}

if (!function_exists('field_info_field_map')) {
	/**
	 * Lists each field's type and bundles, as Drupal 7's field_info_field_map() did.
	 *
	 * @return array<string, array{type: string, bundles: array<string, list<string>>}>
	 *   Keyed by field name.
	 */
	function field_info_field_map(): array
	{
		$map = [];
		foreach (field_info_fields() as $name => $field) {
			$map[$name] = ['type' => $field['type'], 'bundles' => $field['bundles']];
		}
		return $map;
	}
}

if (!function_exists('field_read_field')) {
	/**
	 * Reads one field, as Drupal 7's field_read_field() did.
	 *
	 * Drupal 11 keeps no inactive or deleted fields, so the include flags are not read.
	 *
	 * @return array<string, mixed>|false
	 *   The field, or false when no field has the name.
	 */
	function field_read_field(string $field_name, array $include_additional = []): array|false
	{
		return field_info_field($field_name) ?? false;
	}
}

if (!function_exists('field_read_fields')) {
	/**
	 * Reads the fields that match conditions, as Drupal 7's field_read_fields() did.
	 *
	 * Conditions on keys other than the ones listed are refused and answer an empty list, as
	 * field_read_instances() does. Drupal 11 keeps no deleted fields, so `deleted` true answers
	 * an empty list.
	 *
	 * @param array<string, mixed> $params
	 *   The conditions. Keys not listed are refused.
	 * @param array<string, mixed> $include_additional
	 *   Not read. Drupal 11 keeps no inactive or deleted fields.
	 *
	 * @return array<string, array<string, mixed>>
	 *   Keyed by field name.
	 */
	function field_read_fields(array $params = [], array $include_additional = []): array
	{
		$known = [
			'field_name',
			'entity_type',
			'bundle',
			'type',
			'module',
			'cardinality',
			'translatable',
			'locked',
			'deleted',
		];
		$unknown = array_diff(array_keys($params), $known);
		if ($unknown !== []) {
			CompatibilityRecord::note(
				'field_read_fields()',
				CompatibilityRecord::REFUSED,
				'the condition ' .
					implode(', ', $unknown) .
					' is not read, so the read answers nothing',
			);
			return [];
		}
		if (!empty($params['deleted'])) {
			return [];
		}
		$fields = [];
		foreach (field_info_fields() as $name => $field) {
			if (isset($params['field_name']) && $params['field_name'] !== $name) {
				continue;
			}
			if (isset($params['entity_type']) || isset($params['bundle'])) {
				$bundles = [];
				foreach ($field['bundles'] as $type => $names) {
					if (!isset($params['entity_type']) || $params['entity_type'] === $type) {
						$bundles = array_merge($bundles, $names);
					}
				}
				$on_type = $field['bundles'][$params['entity_type'] ?? ''] ?? null;
				if (isset($params['entity_type']) && $on_type === null) {
					continue;
				}
				if (isset($params['bundle']) && !in_array($params['bundle'], $bundles, true)) {
					continue;
				}
			}
			foreach (['type', 'module', 'cardinality', 'translatable', 'locked'] as $key) {
				if (array_key_exists($key, $params) && $field[$key] != $params[$key]) {
					continue 2;
				}
			}
			$fields[$name] = $field;
		}
		return $fields;
	}
}

if (!function_exists('field_delete_field')) {
	/**
	 * Deletes a field and its instances, as Drupal 7's field_delete_field() did.
	 *
	 * Drupal 11 removes a field storage with its last field config, so the storage is deleted
	 * by that. Field data is removed by the field purge that Drupal 11 queues.
	 */
	function field_delete_field(string $field_name): void
	{
		$configs = \Drupal::entityTypeManager()->getStorage('field_config');
		$configs->delete($configs->loadByProperties(['field_name' => $field_name]));
		$storages = \Drupal::entityTypeManager()->getStorage('field_storage_config');
		$storages->delete($storages->loadByProperties(['field_name' => $field_name]));
		field_cache_clear();
	}
}

if (!function_exists('field_delete_instance')) {
	/**
	 * Deletes one field instance, as Drupal 7's field_delete_instance() did.
	 *
	 * Drupal 11 removes a field storage with its last field config. With `$field_cleanup` false
	 * the storage is marked to persist with no fields, so it stays as Drupal 7's field did.
	 *
	 * @param array<string, mixed> $instance
	 *   Keys: entity_type, bundle, field_name.
	 * @param bool $field_cleanup
	 *   Whether the field goes with its last instance.
	 */
	function field_delete_instance(array $instance, bool $field_cleanup = true): void
	{
		$config = FieldConfig::loadByName(
			$instance['entity_type'],
			$instance['bundle'],
			$instance['field_name'],
		);
		if ($config === null) {
			return;
		}
		$others = array_filter(
			\Drupal::entityTypeManager()
				->getStorage('field_config')
				->loadByProperties(['field_name' => $instance['field_name']]),
			static fn($field) => $field->id() !== $config->id(),
		);
		if (!$field_cleanup && $others === []) {
			$storage = FieldStorageConfig::loadByName(
				$instance['entity_type'],
				$instance['field_name'],
			);
			$storage?->set('persist_with_no_fields', true);
			$storage?->save();
		}
		$config->delete();
		field_cache_clear();
	}
}

if (!function_exists('field_update_field')) {
	/**
	 * Updates a field's storage, as Drupal 7's field_update_field() did.
	 *
	 * Drupal 11 keeps the storage per entity type, so every storage of the field is updated.
	 * Settings merge into the existing ones. Changing the type is refused, as Drupal 7 refused it.
	 *
	 * @param array<string, mixed> $field
	 *   Keys: field_name, and any of type, settings, cardinality, translatable, locked.
	 *
	 * @throws \RuntimeException
	 *   When the field does not exist or the type would change.
	 */
	function field_update_field(array $field): void
	{
		$storages = \Drupal::entityTypeManager()
			->getStorage('field_storage_config')
			->loadByProperties(['field_name' => $field['field_name']]);
		if ($storages === []) {
			throw new RuntimeException('Attempt to update a non-existent field.');
		}
		foreach ($storages as $storage) {
			if (
				isset($field['type']) &&
				anachron_d7_field_type($field['type']) !== $storage->getType()
			) {
				throw new RuntimeException("Cannot change an existing field's type.");
			}
			if (isset($field['settings'])) {
				$storage->setSettings(array_merge($storage->getSettings(), $field['settings']));
			}
			if (isset($field['cardinality'])) {
				$storage->setCardinality((int) $field['cardinality']);
			}
			if (isset($field['translatable'])) {
				$storage->setTranslatable((bool) $field['translatable']);
			}
			if (isset($field['locked'])) {
				$storage->setLocked((bool) $field['locked']);
			}
			$storage->save();
		}
		field_cache_clear();
	}
}

if (!function_exists('field_update_instance')) {
	/**
	 * Updates a field instance, as Drupal 7's field_update_instance() did.
	 *
	 * Drupal 11 keeps an instance as a field config. Label, description, required, settings and
	 * default value write to the config. The widget writes to the form display and each view mode
	 * writes to its view display. A view mode display that is new is disabled, so the mode keeps
	 * using the default display, as a Drupal 7 view mode without custom settings does. Keys left
	 * out keep their current values, where Drupal 7 reset them to defaults. A key outside the
	 * mapped list goes to the config's third-party settings. The read-only keys (id, field_id,
	 * deleted, entity_type, bundle, field_name) are not written.
	 *
	 * A `LegacyFieldInstance` is persisted as its whole copy, so a key unset on it is removed from
	 * the third-party settings too.
	 *
	 * @param array<string, mixed>|LegacyFieldInstance $instance
	 *   Keys: entity_type, bundle, field_name, and any of label, description, required, settings,
	 *   default_value, widget (type, settings, weight) and display (per view mode).
	 *
	 * @throws \RuntimeException
	 *   When the instance does not exist.
	 */
	function field_update_instance(array|LegacyFieldInstance $instance): void
	{
		$wrapped = $instance instanceof LegacyFieldInstance ? $instance : null;
		$instance = $wrapped?->toArray() ?? $instance;
		$config = FieldConfig::loadByName(
			$instance['entity_type'],
			$instance['bundle'],
			$instance['field_name'],
		);
		if (!($config instanceof FieldConfigBase)) {
			throw new RuntimeException(
				"Attempt to update field {$instance['field_name']} on bundle " .
					"{$instance['bundle']} that doesn't exist.",
			);
		}
		$module = LegacyFieldInstance::THIRD_PARTY;
		$legacy_keys = array_flip(LegacyFieldInstance::KEYS);
		foreach (array_diff_key($instance, $legacy_keys) as $key => $value) {
			$config->setThirdPartySetting($module, (string) $key, $value);
		}
		if ($wrapped !== null) {
			foreach (array_keys($config->getThirdPartySettings($module)) as $key) {
				if (!array_key_exists($key, $instance)) {
					$config->unsetThirdPartySetting($module, (string) $key);
				}
			}
		}
		if (array_key_exists('label', $instance)) {
			$config->setLabel($instance['label']);
		}
		if (array_key_exists('description', $instance)) {
			$config->setDescription($instance['description']);
		}
		if (array_key_exists('required', $instance)) {
			$config->setRequired((bool) $instance['required']);
		}
		if (array_key_exists('settings', $instance)) {
			$config->setSettings($instance['settings']);
		}
		if (array_key_exists('default_value', $instance)) {
			$config->setDefaultValue($instance['default_value'] ?? []);
		}
		$config->save();

		$repository = \Drupal::service('entity_display.repository');
		$entity_type = $instance['entity_type'];
		$bundle = $instance['bundle'];
		$field_name = $instance['field_name'];
		if (isset($instance['widget'])) {
			$form = $repository->getFormDisplay($entity_type, $bundle);
			// an instance with no form component reads back as widget type hidden, and Drupal 11 has no such plugin
			if ($instance['widget']['type'] === 'hidden') {
				$form->removeComponent($field_name);
			} else {
				$form->setComponent(
					$field_name,
					anachron_field_component('widget', $instance['widget']['type'], [
						'settings' => $instance['widget']['settings'] ?? [],
						'weight' => $instance['widget']['weight'] ?? 0,
					]),
				);
			}
			$form->save();
		}
		foreach ($instance['display'] ?? [] as $view_mode => $display) {
			$view = $repository->getViewDisplay($entity_type, $bundle, $view_mode);
			if ($display['type'] === 'hidden') {
				$view->removeComponent($field_name);
			} else {
				$view->setComponent(
					$field_name,
					anachron_field_component('formatter', $display['type'], [
						'label' => $display['label'] ?? 'hidden',
						'settings' => $display['settings'] ?? [],
						'weight' => $display['weight'] ?? 0,
					]),
				);
			}
			if ($view->isNew() && $view_mode !== 'default') {
				$view->disable();
			}
			$view->save();
		}
		field_cache_clear();
	}
}

if (!function_exists('field_view_mode_settings')) {
	/**
	 * Lists each view mode of a bundle and whether it has its own display, as Drupal 7 did.
	 *
	 * A view mode has custom settings when its Drupal 11 view display exists and is enabled. A
	 * disabled or missing display uses the default display.
	 *
	 * @return array<string, array{custom_settings: bool}>
	 *   Keyed by view mode.
	 */
	function field_view_mode_settings(string $entity_type, string $bundle): array
	{
		$repository = \Drupal::service('entity_display.repository');
		$modes = $repository->getViewModeOptionsByBundle($entity_type, $bundle);
		$settings = [];
		foreach (array_keys($modes) as $mode) {
			$display = EntityViewDisplay::load("$entity_type.$bundle.$mode");
			$settings[$mode] = ['custom_settings' => $display?->status() ?? false];
		}
		return $settings;
	}
}

if (!function_exists('field_get_items')) {
	/**
	 * Returns a field's items in a language, as Drupal 7's field_get_items() did.
	 *
	 * The language is the entity's own when none is given. Drupal 7's fallback to LANGUAGE_NONE
	 * is not applied, so a language with no translation answers false.
	 *
	 * @param string $entity_type
	 *   Unused. The entity carries its own type.
	 * @param mixed $entity
	 *   The entity.
	 * @param string $field_name
	 *   The field.
	 * @param string|null $langcode
	 *   The language, or null for the entity's own.
	 *
	 * @return array<int, array<string, mixed>>|false
	 *   The items keyed by delta, or false when the field is not on the entity.
	 */
	function field_get_items(
		string $entity_type,
		$entity,
		string $field_name,
		?string $langcode = null,
	) {
		$entity = DeclaredFields::entity($entity_type, $entity);
		$translation = anachron_d7_translation($entity, $langcode);
		if ($translation === null || !$translation->hasField($field_name)) {
			return false;
		}
		return $translation->get($field_name)->getValue();
	}
}

if (!function_exists('field_view_field')) {
	/**
	 * Renders one field of an entity, as Drupal 7's field_view_field() did.
	 *
	 * A view mode name renders with that view display. An empty array renders with the default
	 * view display, which is what Drupal 7 did with no display settings. Other arrays are refused,
	 * because Drupal 11 renders from a display entity and has no per-call settings array.
	 *
	 * @param string $entity_type
	 *   Unused. The entity carries its own type.
	 * @param mixed $entity
	 *   The entity.
	 * @param string $field_name
	 *   The field.
	 * @param array<string, mixed>|string $display
	 *   A view mode name, or an empty array.
	 * @param string|null $langcode
	 *   The language, or null for the entity's own.
	 *
	 * @return array<string, mixed>
	 *   The render array, or an empty array when the field is not on the entity.
	 */
	function field_view_field(
		string $entity_type,
		$entity,
		string $field_name,
		array|string $display = [],
		?string $langcode = null,
	): array {
		$entity = DeclaredFields::entity($entity_type, $entity);
		$translation = anachron_d7_translation($entity, $langcode);
		if ($translation === null || !$translation->hasField($field_name)) {
			return [];
		}
		return $translation->get($field_name)->view($display === [] ? 'default' : $display);
	}
}

if (!function_exists('field_attach_view')) {
	/**
	 * Renders the fields of an entity in a view mode, as Drupal 7's field_attach_view() did.
	 *
	 * Builds the entity in the view mode and keeps the field keys. The options array is not read.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param mixed $entity
	 *   The entity.
	 * @param string $view_mode
	 *   The view mode.
	 * @param string|null $langcode
	 *   The language, or null for the entity's own.
	 * @param array<string, mixed> $options
	 *   Not read.
	 *
	 * @return array<string, mixed>
	 *   The field render arrays keyed by field name.
	 */
	function field_attach_view(
		string $entity_type,
		$entity,
		string $view_mode,
		?string $langcode = null,
		array $options = [],
	): array {
		$entity = LegacyEntity::unwrap($entity);
		$object = $entity;
		$entity = DeclaredFields::entity($entity_type, $entity);
		$translation = anachron_d7_translation($entity, $langcode);
		if ($translation === null) {
			return [];
		}
		$builder = \Drupal::entityTypeManager()->getViewBuilder($entity_type);
		$build = $builder->view($translation, $view_mode);
		// an object's caller gets the built fields, not a lazy builder keyed on an entity
		if ($entity !== $object && $builder instanceof EntityViewBuilder) {
			$build = $builder->build($build);
		}
		return array_intersect_key(
			$build,
			array_flip(array_keys($translation->getFieldDefinitions())),
		);
	}
}

if (!function_exists('field_access')) {
	/**
	 * Says whether an operation on a field is allowed, as Drupal 7's field_access() did.
	 *
	 * Drupal 11 decides field access on the entity's field item list. Without an entity there is
	 * nothing to ask, so the answer is deny. Drupal 7 answered true when no module denied.
	 *
	 * @param string $op
	 *   "view" or "edit". Any other operation is denied.
	 * @param array<string, mixed> $field
	 *   The field, with a field_name key.
	 * @param string $entity_type
	 *   Unused. The entity carries its own type.
	 * @param mixed $entity
	 *   The entity, or null.
	 * @param \Drupal\Core\Session\AccountInterface|null $account
	 *   The account, or null for the current user.
	 *
	 * @return bool
	 *   True when access is granted.
	 */
	function field_access(
		string $op,
		array $field,
		string $entity_type,
		$entity = null,
		?AccountInterface $account = null,
	): bool {
		$entity = LegacyEntity::unwrap($entity);
		if (
			!($entity instanceof FieldableEntityInterface) ||
			!in_array($op, ['view', 'edit'], true) ||
			!$entity->hasField($field['field_name'])
		) {
			return false;
		}
		$account ??= \Drupal::currentUser();
		return $entity->get($field['field_name'])->access($op, $account);
	}
}

if (!function_exists('field_is_translatable')) {
	/**
	 * Says whether a field can hold translations, as Drupal 7's field_is_translatable() did.
	 *
	 * Drupal 7 also required a translation handler. Drupal 11 asks whether the entity type is
	 * translatable.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param array<string, mixed> $field
	 *   The field, with a translatable key.
	 */
	function field_is_translatable(string $entity_type, array $field): bool
	{
		$definition = \Drupal::entityTypeManager()->getDefinition($entity_type, false);
		return !empty($field['translatable']) && ($definition?->isTranslatable() ?? false);
	}
}

if (!function_exists('field_filter_xss')) {
	/**
	 * Filters administrator-entered markup to a short tag list, as Drupal 7 did.
	 *
	 * @param string $string
	 *   The markup.
	 *
	 * @return string
	 *   The filtered markup.
	 */
	function field_filter_xss($string): string
	{
		return Xss::filter($string, [
			'a',
			'b',
			'big',
			'code',
			'del',
			'em',
			'i',
			'ins',
			'pre',
			'q',
			'small',
			'span',
			'strong',
			'sub',
			'sup',
			'tt',
			'ol',
			'ul',
			'li',
			'p',
			'br',
			'img',
		]);
	}
}

if (!function_exists('field_extract_bundle')) {
	/**
	 * Returns the bundle name from a bundle or a name, as Drupal 7's field_extract_bundle() did.
	 *
	 * @param string $entity_type
	 *   Unused. A Drupal 11 bundle entity carries its own ID.
	 * @param \Drupal\Core\Entity\EntityInterface|string $bundle
	 *   The bundle name, or a bundle entity.
	 *
	 * @return string|null
	 *   The name, or null when the value is neither.
	 */
	function field_extract_bundle(string $entity_type, $bundle): ?string
	{
		if (is_string($bundle)) {
			return $bundle;
		}
		if ($bundle instanceof EntityInterface) {
			return $bundle->id();
		}
		return null;
	}
}

if (!function_exists('_field_sql_storage_columnname')) {
	/**
	 * Names a field's column in its table, as Drupal 7's field_sql_storage did.
	 *
	 * Drupal 11 names a column `{field}_{column}` and keeps the reserved `deleted` column bare.
	 * The table itself is named per entity type on Drupal 11, which this function does not say.
	 *
	 * @param string $name
	 *   The field name.
	 * @param string $column
	 *   The column name.
	 *
	 * @return string
	 *   The column name.
	 */
	function _field_sql_storage_columnname($name, $column): string
	{
		return $column === 'deleted' ? $column : "{$name}_{$column}";
	}
}

if (!function_exists('_field_sql_storage_tablename')) {
	/**
	 * Names a field's data table, as Drupal 7's field_sql_storage did.
	 *
	 * Drupal 11 keeps a field's values in a dedicated table per entity type. That table is named,
	 * so Drupal 7 code querying it reads the same rows. A deleted field has no table on Drupal 11,
	 * so it gets the Drupal 7 name.
	 *
	 * @param array<string, mixed> $field
	 *   The field, as field_info_field() lists it.
	 */
	function _field_sql_storage_tablename($field): string
	{
		// drupal 7 views code passes a field that is not there, which only warned
		if (empty($field['field_name'])) {
			return 'field_data_';
		}
		if (!empty($field['deleted'])) {
			return "field_deleted_data_{$field['id']}";
		}
		return anachron_d7_field_table($field, false) ?? "field_data_{$field['field_name']}";
	}
}

if (!function_exists('_field_sql_storage_revision_tablename')) {
	/**
	 * Names a field's revision table, as Drupal 7's field_sql_storage did.
	 *
	 * @param array<string, mixed> $field
	 *   The field, as field_info_field() lists it.
	 */
	function _field_sql_storage_revision_tablename($field): string
	{
		if (empty($field['field_name'])) {
			return 'field_revision_';
		}
		if (!empty($field['deleted'])) {
			return "field_deleted_revision_{$field['id']}";
		}
		return anachron_d7_field_table($field, true) ?? "field_revision_{$field['field_name']}";
	}
}

if (!function_exists('field_attach_prepare_view')) {
	/**
	 * Prepares the fields of entities for display, as Drupal 7's field_attach_prepare_view() did.
	 *
	 * Field module hooks run first through _field_invoke_multiple(). Then each entity's formatters
	 * for the view mode get their prepareView() call on the entity's field items. An entity is
	 * prepared once, as Drupal 7 marked it.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param array<int|string, object> $entities
	 *   The entities keyed by ID.
	 * @param string $view_mode
	 *   The view mode.
	 * @param string|null $langcode
	 *   The language, or null for the entity's own.
	 * @param array<string, mixed> $options
	 *   Passed to the field module hooks.
	 */
	function field_attach_prepare_view(
		$entity_type,
		$entities,
		$view_mode,
		$langcode = null,
		$options = [],
	): void {
		$options = is_array($options) ? $options : [];
		$prepare = [];
		foreach ($entities as $id => $entity) {
			$entity = DeclaredFields::entity($entity_type, LegacyEntity::unwrap($entity));
			if (!anachron_d7_prepare_state($entity, 'field_view', true)) {
				$prepare[$id] = $entity;
			}
		}
		if ($prepare === []) {
			return;
		}
		$null = null;
		_field_invoke_multiple('prepare_view', $entity_type, $prepare, $null, $null, $options);
		foreach ($prepare as $id => $entity) {
			$translation = anachron_d7_translation($entity, $langcode) ?? $entity;
			$display = EntityViewDisplay::collectRenderDisplay($translation, $view_mode);
			foreach (array_keys($display->getComponents()) as $name) {
				$renderer = $display->getRenderer($name);
				if ($renderer instanceof FormatterInterface && $translation->hasField($name)) {
					$renderer->prepareView([$id => $translation->get($name)]);
				}
			}
		}
	}
}

if (!function_exists('field_form_get_state')) {
	/**
	 * Reads a field's processing state from $form_state, as Drupal 7's field_form_get_state() did.
	 *
	 * @param list<string> $parents
	 *   The #parents of the form the field lives in.
	 * @param string $field_name
	 *   The field name.
	 * @param string $langcode
	 *   The language of the field values.
	 * @param mixed $form_state
	 *   The form state, changed in place when it is an array.
	 *
	 * @return array<string, mixed>|null
	 *   Keys: field, instance, items_count, array_parents, errors. Null when none was stored.
	 */
	function field_form_get_state($parents, $field_name, $langcode, &$form_state)
	{
		return anachron_d7_form_state_get(
			$form_state,
			anachron_d7_field_form_state_parents($parents, $field_name, $langcode),
		);
	}
}

if (!function_exists('field_form_set_state')) {
	/**
	 * Stores a field's processing state in $form_state, as Drupal 7's field_form_set_state() did.
	 *
	 * @param list<string> $parents
	 *   The #parents of the form the field lives in.
	 * @param string $field_name
	 *   The field name.
	 * @param string $langcode
	 *   The language of the field values.
	 * @param mixed $form_state
	 *   The form state, changed in place.
	 * @param array<string, mixed> $field_state
	 *   The state. See field_form_get_state() for its keys.
	 */
	function field_form_set_state(
		$parents,
		$field_name,
		$langcode,
		&$form_state,
		$field_state,
	): void {
		anachron_d7_form_state_set(
			$form_state,
			anachron_d7_field_form_state_parents($parents, $field_name, $langcode),
			$field_state,
		);
	}
}

if (!function_exists('field_widget_field')) {
	/**
	 * Returns the field definition a widget helper callback was built for, as Drupal 7 did.
	 *
	 * @param array<string, mixed> $element
	 *   The widget element, with #field_parents, #field_name and #language.
	 * @param mixed $form_state
	 *   The form state.
	 *
	 * @return array<string, mixed>|null
	 *   The field, or null when the form state holds none for the element.
	 */
	function field_widget_field($element, $form_state): ?array
	{
		$field_state = field_form_get_state(
			$element['#field_parents'] ?? [],
			$element['#field_name'],
			$element['#language'] ?? LANGUAGE_NONE,
			$form_state,
		);
		return $field_state['field'] ?? null;
	}
}

if (!function_exists('field_widget_instance')) {
	/**
	 * Returns the field instance a widget helper callback was built for, as Drupal 7 did.
	 *
	 * @param array<string, mixed> $element
	 *   The widget element, with #field_parents, #field_name and #language.
	 * @param mixed $form_state
	 *   The form state.
	 *
	 * @return mixed
	 *   The instance, or null when the form state holds none for the element.
	 */
	function field_widget_instance($element, $form_state): mixed
	{
		$field_state = field_form_get_state(
			$element['#field_parents'] ?? [],
			$element['#field_name'],
			$element['#language'] ?? LANGUAGE_NONE,
			$form_state,
		);
		return $field_state['instance'] ?? null;
	}
}

if (!function_exists('field_behaviors_widget')) {
	/**
	 * Returns a widget's behaviour for one operation, as Drupal 7's field_behaviors_widget() did.
	 *
	 * Drupal 11 widgets declare no behaviours, so a widget with no behaviour for the operation gets
	 * FIELD_BEHAVIOR_DEFAULT, which is what Drupal 7 gave the same case.
	 *
	 * @param int $op
	 *   One of the FIELD_BEHAVIOR_* values.
	 * @param array<string, mixed> $instance
	 *   The instance, with a widget type.
	 */
	function field_behaviors_widget($op, $instance): int
	{
		$info = field_info_widget_types($instance['widget']['type']);
		return $info['behaviors'][$op] ?? FIELD_BEHAVIOR_DEFAULT;
	}
}

if (!function_exists('_field_invoke_multiple')) {
	/**
	 * Calls one field hook on many entities, as Drupal 7's _field_invoke_multiple() did.
	 *
	 * The hook is {module}_field_{op}, or field_default_{op} when $options['default'] is set. It is
	 * called once per field and language with the entities, field, instances, language and items,
	 * and its results are collected by entity. Drupal 11 field types are plugins with no hook, so a
	 * field gets only the module hooks that a module still defines.
	 *
	 * @param string $op
	 *   The operation, such as prepare_view.
	 * @param string $entity_type
	 *   The entity type.
	 * @param array<int|string, object> $entities
	 *   The entities keyed by ID.
	 * @param mixed $a
	 *   Passed to the hook by reference.
	 * @param mixed $b
	 *   Passed to the hook by reference.
	 * @param array<string, mixed> $options
	 *   Keys: default, deleted (ignored, as Drupal 11 keeps no deleted fields), language.
	 *
	 * @return array<int|string, array<mixed>>
	 *   The results keyed by entity ID.
	 */
	function _field_invoke_multiple(
		$op,
		$entity_type,
		$entities,
		&$a = null,
		&$b = null,
		$options = [],
	): array {
		$options += ['default' => false, 'deleted' => false, 'language' => null];
		$fields = [];
		$grouped = [];
		$return = [];
		foreach ($entities as $id => $entity) {
			$bundle = $entity->bundle();
			foreach (field_info_instances($entity_type, $bundle) as $field_name => $instance) {
				$field = field_info_field($field_name);
				if ($field === null) {
					continue;
				}
				$function = $options['default']
					? 'field_default_' . $op
					: $field['module'] . '_field_' . $op;
				if (!function_exists($function)) {
					continue;
				}
				$fields[$field_name] = $field;
				$language =
					is_array($options['language']) && !empty($options['language'][$id])
						? $options['language'][$id]
						: $options['language'];
				$available = field_available_languages($entity_type, $field);
				foreach (anachron_d7_language_suggestion($available, $language) as $langcode) {
					$grouped[$field_name][$langcode]['entities'][$id] = $entity;
					$grouped[$field_name][$langcode]['instances'][$id] = $instance;
					$grouped[$field_name][$langcode]['items'][$id] = anachron_d7_entity_items(
						$entity,
						$field_name,
						$langcode,
					);
				}
			}
			$return[$id] = [];
		}
		foreach ($grouped as $field_name => $by_language) {
			$field = $fields[$field_name];
			$function = $options['default']
				? 'field_default_' . $op
				: $field['module'] . '_field_' . $op;
			foreach ($by_language as $langcode => $group) {
				$items = $group['items'];
				$results = $function(
					$entity_type,
					$group['entities'],
					$field,
					$group['instances'],
					$langcode,
					$items,
					$a,
					$b,
				);
				foreach ($results ?? [] as $id => $result) {
					if (is_array($result)) {
						$return[$id] = array_merge($return[$id], $result);
					} else {
						$return[$id][] = $result;
					}
				}
				foreach ($group['entities'] as $id => $entity) {
					$translation = anachron_d7_translation($entity, $langcode);
					$changed = $items[$id] ?? [];
					$stored = anachron_d7_entity_items($entity, $field_name, $langcode);
					if ($translation !== null && $changed !== $stored) {
						$translation->set($field_name, array_values($changed));
					}
				}
			}
		}
		return $return;
	}
}

if (!function_exists('field_attach_rename_bundle')) {
	/**
	 * Renames a bundle's fields, as Drupal 7's field_attach_rename_bundle() did.
	 *
	 * Each field config of the bundle is recreated under the new bundle and the old one is deleted.
	 * The storage's dedicated tables get the new bundle name in their bundle column. The bundle's
	 * settings variable moves with it.
	 *
	 * @param string $entity_type
	 *   The entity type the bundle belongs to.
	 * @param string $bundle_old
	 *   The bundle's current name.
	 * @param string $bundle_new
	 *   The bundle's new name.
	 */
	function field_attach_rename_bundle($entity_type, $bundle_old, $bundle_new): void
	{
		foreach (FieldConfig::loadMultiple() as $field) {
			if (
				$field->getTargetEntityTypeId() !== $entity_type ||
				$field->getTargetBundle() !== $bundle_old
			) {
				continue;
			}
			$values = $field->toArray();
			unset($values['id'], $values['uuid'], $values['_core'], $values['dependencies']);
			$values['bundle'] = $bundle_new;
			FieldConfig::create($values)->save();
			$field->delete();
		}
		$database = \Drupal::database();
		$storage = \Drupal::entityTypeManager()->getStorage($entity_type);
		if (
			$storage instanceof SqlContentEntityStorage &&
			$storage->getTableMapping() instanceof DefaultTableMapping
		) {
			$mapping = $storage->getTableMapping();
			$definitions = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions(
				$entity_type,
			);
			foreach ($definitions as $definition) {
				if (!($definition instanceof FieldStorageConfigInterface)) {
					continue;
				}
				$tables = [
					$mapping->getDedicatedDataTableName($definition),
					$mapping->getDedicatedRevisionTableName($definition),
				];
				foreach (array_unique($tables) as $table) {
					if ($database->schema()->fieldExists($table, 'bundle')) {
						$database
							->update($table)
							->fields(['bundle' => $bundle_new])
							->condition('bundle', $bundle_old)
							->execute();
					}
				}
			}
		}
		field_cache_clear();
		$settings = variable_get('field_bundle_settings_' . $entity_type . '__' . $bundle_old, []);
		variable_set('field_bundle_settings_' . $entity_type . '__' . $bundle_new, $settings);
		variable_del('field_bundle_settings_' . $entity_type . '__' . $bundle_old);
		module_invoke_all('field_attach_rename_bundle', $entity_type, $bundle_old, $bundle_new);
	}
}

if (!function_exists('field_attach_preprocess')) {
	/**
	 * Fills the template variables with field values, as Drupal 7's field_attach_preprocess() did.
	 *
	 * A field gets a variable when the render element for it names a language. The value is that
	 * language's items on the entity, or null when there are none. drupal_alter() then runs.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param object $entity
	 *   The entity.
	 * @param array<string, mixed> $element
	 *   The render element of the entity.
	 * @param array<mixed> $variables
	 *   The template variables, changed in place.
	 */
	function field_attach_preprocess($entity_type, $entity, $element, &$variables): void
	{
		$bundle = $entity->bundle();
		foreach (field_info_instances($entity_type, $bundle) as $field_name => $instance) {
			if (isset($element[$field_name]['#language'])) {
				$langcode = $element[$field_name]['#language'];
				$items = anachron_d7_entity_items($entity, $field_name, $langcode);
				$variables[$field_name] = $items === [] ? null : $items;
			}
		}
		$context = [
			'entity_type' => $entity_type,
			'entity' => $entity,
			'element' => $element,
		];
		drupal_alter('field_attach_preprocess', $variables, $context);
	}
}

if (!function_exists('field_info_field_by_id')) {
	/**
	 * Returns a field by its ID, as Drupal 7's field_info_field_by_id() did.
	 *
	 * Drupal 11 field storages are named by strings such as node.field_tags. Drupal 7's numeric
	 * field IDs came from a table Drupal 11 does not keep, so a numeric ID finds no field.
	 *
	 * @param mixed $field_id
	 *   The field storage ID, such as node.field_tags.
	 *
	 * @return array<string, mixed>|null
	 *   The field, or null when none has the ID.
	 */
	function field_info_field_by_id($field_id): ?array
	{
		foreach (field_info_fields() as $field) {
			if ((string) $field['id'] === (string) $field_id) {
				return $field;
			}
		}
		return null;
	}
}

if (!function_exists('field_valid_language')) {
	/**
	 * Returns a language code a field can use, as Drupal 7's field_valid_language() did.
	 *
	 * An enabled content language is returned as it is. Any other code gets the default language,
	 * or the current content language when $default is false.
	 */
	function field_valid_language($langcode, $default = true): string
	{
		if (in_array($langcode, anachron_d7_content_languages(), true)) {
			return $langcode;
		}
		$manager = \Drupal::languageManager();
		return $default
			? $manager->getDefaultLanguage()->getId()
			: $manager->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)->getId();
	}
}

if (!function_exists('field_available_languages')) {
	/**
	 * Lists the languages a field can be in, as Drupal 7's field_available_languages() did.
	 *
	 * A translatable field has every enabled content language, after the field_available_languages
	 * alter. Any other field has LANGUAGE_NONE alone.
	 *
	 * @param string $entity_type
	 *   The entity type the field is attached to.
	 * @param array<string, mixed> $field
	 *   The field, as field_info_field() lists it.
	 *
	 * @return list<string>
	 *   The language codes.
	 */
	function field_available_languages($entity_type, $field): array
	{
		if (!field_is_translatable($entity_type, $field)) {
			return [LANGUAGE_NONE];
		}
		$languages = anachron_d7_content_languages();
		$context = ['entity_type' => $entity_type, 'field' => $field];
		drupal_alter('field_available_languages', $languages, $context);
		return $languages;
	}
}

if (!function_exists('field_language')) {
	/**
	 * Returns the language each field of an entity is shown in, as Drupal 7's field_language() did.
	 *
	 * A field is shown in the requested language when the entity has values for it there, and in
	 * LANGUAGE_NONE otherwise. Drupal 7 translation handlers and the field_language alter are not
	 * run; Drupal 11 applies its own language fallback when it renders.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param object $entity
	 *   The entity.
	 * @param string|null $field_name
	 *   The field, or null for every field.
	 * @param string|null $langcode
	 *   The language to show, or null for the current content language.
	 *
	 * @return string|array<string, string>
	 *   The language for $field_name, or every field's language when it is null.
	 */
	function field_language(
		$entity_type,
		$entity,
		$field_name = null,
		$langcode = null,
	): string|array {
		$langcode = field_valid_language($langcode, false);
		$display = [];
		foreach (field_info_instances($entity_type, $entity->bundle()) as $name => $instance) {
			$items = anachron_d7_entity_items($entity, $name, $langcode);
			$display[$name] = $items === [] ? LANGUAGE_NONE : $langcode;
		}
		return $field_name === null ? $display : $display[$field_name] ?? LANGUAGE_NONE;
	}
}

if (!function_exists('list_allowed_values')) {
	/**
	 * Returns the allowed values of a list field, as Drupal 7's list module did.
	 *
	 * The allowed_values_function setting supplies the values when it names a function that exists.
	 * Otherwise the allowed_values setting does. A callback that sets $cacheable to false is asked
	 * again on each call.
	 *
	 * @param array<string, mixed> $field
	 *   The field.
	 * @param array<string, mixed>|null $instance
	 *   The instance, or null.
	 * @param string|null $entity_type
	 *   The entity type, or null.
	 * @param object|null $entity
	 *   The entity, or null.
	 *
	 * @return array<int|string, string>
	 *   The stored values keyed to their labels.
	 */
	function list_allowed_values(
		$field,
		$instance = null,
		$entity_type = null,
		$entity = null,
	): array {
		static $allowed_values = [];
		if (isset($allowed_values[$field['id']])) {
			return $allowed_values[$field['id']];
		}
		[$values, $cacheable] = anachron_d7_list_values($field, $instance, $entity_type, $entity);
		if (!$cacheable) {
			return $values;
		}
		$allowed_values[$field['id']] = $values;
		return $values;
	}
}

if (!function_exists('field_bundle_settings')) {
	/**
	 * Reads or sets a bundle's field display settings, as Drupal 7's field_bundle_settings() did.
	 *
	 * The settings are kept in the field_bundle_settings_ENTITY__BUNDLE variable.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param string $bundle
	 *   The bundle name.
	 * @param array<string, mixed>|null $settings
	 *   The settings to store, or null to read them.
	 *
	 * @return array<string, mixed>|null
	 *   The settings, with view_modes and extra_fields filled in. Null after a write.
	 */
	function field_bundle_settings($entity_type, $bundle, $settings = null): ?array
	{
		if (isset($settings)) {
			variable_set('field_bundle_settings_' . $entity_type . '__' . $bundle, $settings);
			field_info_cache_clear();
			return null;
		}
		$settings = variable_get('field_bundle_settings_' . $entity_type . '__' . $bundle, []);
		$settings += [
			'view_modes' => [],
			'extra_fields' => [],
		];
		$settings['extra_fields'] += [
			'form' => [],
			'display' => [],
		];
		return $settings;
	}
}

if (!function_exists('field_attach_delete_bundle')) {
	/**
	 * Deletes a bundle's instances and settings, as Drupal 7's field_attach_delete_bundle() did.
	 *
	 * A field used by no other bundle is deleted with its last instance.
	 *
	 * @param string $entity_type
	 *   The entity type the bundle belongs to.
	 * @param string $bundle
	 *   The bundle name.
	 */
	function field_attach_delete_bundle($entity_type, $bundle): void
	{
		$instances = [];
		foreach (array_keys(field_info_instances($entity_type, $bundle)) as $field_name) {
			$instance = [
				'entity_type' => $entity_type,
				'bundle' => $bundle,
				'field_name' => $field_name,
			];
			field_delete_instance($instance);
			$instances[] = $instance;
		}
		field_cache_clear();
		variable_del('field_bundle_settings_' . $entity_type . '__' . $bundle);
		module_invoke_all('field_attach_delete_bundle', $entity_type, $bundle, $instances);
	}
}

if (!function_exists('field_attach_form')) {
	/**
	 * Adds the field widgets of an entity to a form, as Drupal 7's field_attach_form() did.
	 *
	 * The entity's default form display builds the widgets. Each field's state is stored in the
	 * form state under the path Drupal 7 used, so field_widget_field() and
	 * field_widget_instance() answer for it. The field_attach_form hooks run last.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param object $entity
	 *   The entity.
	 * @param array<mixed> $form
	 *   The form, changed in place.
	 * @param mixed $form_state
	 *   The form state.
	 * @param string|null $langcode
	 *   The language the values are entered in, or null for the default.
	 * @param array<string, mixed> $options
	 *   Not read.
	 */
	function field_attach_form(
		$entity_type,
		$entity,
		array &$form,
		&$form_state,
		$langcode = null,
		$options = [],
	): void {
		$options = is_array($options) ? $options : [];
		$form += ['#parents' => []];
		$entity = DeclaredFields::entity($entity_type, LegacyEntity::unwrap($entity));
		$bundle = $entity->bundle();
		$language = field_valid_language($langcode);
		anachron_d7_with_form_state($form_state, static function (FormStateInterface $state) use (
			$entity_type,
			$entity,
			&$form,
			$bundle,
		): void {
			\Drupal::service('entity_display.repository')
				->getFormDisplay($entity_type, $bundle)
				->buildForm($entity, $form, $state);
		});
		foreach (field_info_instances($entity_type, $bundle) as $field_name => $instance) {
			field_form_set_state($form['#parents'], $field_name, $language, $form_state, [
				'field' => field_info_field($field_name),
				'instance' => $instance,
				'items_count' => 0,
				'array_parents' => [],
				'errors' => [],
			]);
		}
		$form['#entity_type'] = $entity_type;
		$form['#bundle'] = $bundle;
		foreach (module_implements('field_attach_form') as $module) {
			$function = $module . '_field_attach_form';
			$function($entity_type, $entity, $form, $form_state, $langcode);
		}
	}
}

if (!function_exists('field_attach_form_validate')) {
	/**
	 * Copies submitted field values onto an entity and validates them, as Drupal 7 did.
	 *
	 * A validation failure is set on the form state by field name, so the form shows it.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param object $entity
	 *   The entity, changed in place.
	 * @param array<string, mixed> $form
	 *   The form the values were submitted on.
	 * @param mixed $form_state
	 *   The form state.
	 * @param array<string, mixed> $options
	 *   Passed to field_attach_validate().
	 */
	function field_attach_form_validate(
		$entity_type,
		$entity,
		$form,
		&$form_state,
		$options = [],
	): void {
		$options = is_array($options) ? $options : [];
		$entity = LegacyEntity::unwrap($entity);
		$object = $entity;
		$entity = DeclaredFields::entity($entity_type, $entity);
		anachron_d7_with_form_state($form_state, static function (FormStateInterface $state) use (
			$entity_type,
			$entity,
			$object,
			$form,
			$options,
		): void {
			\Drupal::service('entity_display.repository')
				->getFormDisplay($entity_type, $entity->bundle())
				->extractFormValues($entity, $form, $state);
			if ($entity !== $object) {
				DeclaredFields::copy($entity, $object);
			}
			try {
				field_attach_validate($entity_type, $entity, $options);
			} catch (FieldValidationException $exception) {
				foreach ($exception->errors as $field_name => $by_language) {
					foreach ($by_language as $by_delta) {
						foreach ($by_delta as $errors) {
							foreach ($errors as $error) {
								$state->setErrorByName($field_name, $error['message']);
							}
						}
					}
				}
			}
		});
	}
}

if (!function_exists('field_attach_submit')) {
	/**
	 * Copies submitted field values onto an entity, as Drupal 7's field_attach_submit() did.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param object $entity
	 *   The entity, changed in place.
	 * @param array<string, mixed> $form
	 *   The form the values were submitted on.
	 * @param mixed $form_state
	 *   The form state.
	 * @param array<string, mixed> $options
	 *   Not read.
	 */
	function field_attach_submit($entity_type, $entity, $form, &$form_state, $options = []): void
	{
		$entity = LegacyEntity::unwrap($entity);
		$built = DeclaredFields::entity($entity_type, $entity);
		anachron_d7_with_form_state($form_state, static function (FormStateInterface $state) use (
			$entity_type,
			$built,
			$form,
		): void {
			\Drupal::service('entity_display.repository')
				->getFormDisplay($entity_type, $built->bundle())
				->extractFormValues($built, $form, $state);
		});
		if ($built !== $entity) {
			DeclaredFields::copy($built, $entity);
		}
		foreach (module_implements('field_attach_submit') as $module) {
			$function = $module . '_field_attach_submit';
			$function($entity_type, $entity, $form, $form_state);
		}
	}
}

if (!function_exists('field_attach_validate')) {
	/**
	 * Validates an entity's fields, as Drupal 7's field_attach_validate() did.
	 *
	 * The entity's constraints give the errors, keyed by field, language and delta. Errors that
	 * no field are not kept. The field_attach_validate hooks may add errors. Any error throws
	 * FieldValidationException.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param object $entity
	 *   The entity.
	 * @param array<string, mixed> $options
	 *   Not read.
	 *
	 * @throws FieldValidationException
	 */
	function field_attach_validate($entity_type, $entity, $options = []): void
	{
		$errors = [];
		$entity = LegacyEntity::unwrap($entity);
		$validated = DeclaredFields::entity($entity_type, $entity);
		if ($validated instanceof ContentEntityInterface) {
			$language = $validated->language()->getId();
			foreach ($validated->validate() as $violation) {
				$path = explode('.', $violation->getPropertyPath());
				$field_name = $path[0];
				if (!$validated->hasField($field_name)) {
					continue;
				}
				$delta = isset($path[1]) && ctype_digit($path[1]) ? (int) $path[1] : 0;
				$errors[$field_name][$language][$delta][] = [
					'error' => $violation->getCode(),
					'message' => (string) $violation->getMessage(),
				];
			}
		}
		foreach (module_implements('field_attach_validate') as $module) {
			$function = $module . '_field_attach_validate';
			$function($entity_type, $entity, $errors);
		}
		if ($errors !== []) {
			throw new FieldValidationException($errors);
		}
	}
}

if (!function_exists('field_attach_presave')) {
	/**
	 * Runs the presave step for an entity's fields, as Drupal 7's field_attach_presave() did.
	 *
	 * Each field's items get their presave step, then the field_attach_presave hooks run.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param object $entity
	 *   The entity.
	 */
	function field_attach_presave($entity_type, $entity): void
	{
		$entity = LegacyEntity::unwrap($entity);
		if ($entity instanceof FieldableEntityInterface) {
			foreach ($entity->getFields() as $items) {
				$items->preSave();
			}
		}
		module_invoke_all('field_attach_presave', $entity_type, $entity);
	}
}

if (!function_exists('field_attach_update')) {
	/**
	 * Saves an entity's field values, as Drupal 7's field_attach_update() did.
	 *
	 * Drupal 11 writes field values in the entity save. The entity is saved here, unless this call
	 * is already saving it, which stops a save hook from calling back in without end.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param object $entity
	 *   The entity.
	 */
	function field_attach_update($entity_type, $entity): void
	{
		$entity = LegacyEntity::unwrap($entity);
		if (is_object($entity) && !($entity instanceof EntityInterface)) {
			if (!DeclaredFields::write($entity_type, $entity, true)) {
				anachron_d7_field_attach_refusal('field_attach_update', $entity_type);
			}
		}
		static $saving = null;
		$saving ??= new WeakMap();
		if ($entity instanceof ContentEntityInterface && !isset($saving[$entity])) {
			$saving[$entity] = true;
			try {
				$entity->save();
			} finally {
				unset($saving[$entity]);
			}
		}
		module_invoke_all('field_attach_update', $entity_type, $entity);
	}
}

if (!function_exists('field_attach_insert')) {
	/**
	 * Stores an entity's new field values, as Drupal 7's field_attach_insert() did.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param object $entity
	 *   The entity.
	 */
	function field_attach_insert($entity_type, $entity): void
	{
		$entity = LegacyEntity::unwrap($entity);
		if (!DeclaredFields::write($entity_type, $entity, false)) {
			anachron_d7_field_attach_refusal('field_attach_insert', $entity_type);
		}
		module_invoke_all('field_attach_insert', $entity_type, $entity);
	}
}

if (!function_exists('field_attach_delete')) {
	/**
	 * Deletes an entity's field values, as Drupal 7's field_attach_delete() did.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param object $entity
	 *   The entity.
	 */
	function field_attach_delete($entity_type, $entity): void
	{
		$entity = LegacyEntity::unwrap($entity);
		if (!DeclaredFields::delete($entity_type, $entity)) {
			anachron_d7_field_attach_refusal('field_attach_delete', $entity_type);
		}
		module_invoke_all('field_attach_delete', $entity_type, $entity);
	}
}

if (!function_exists('field_attach_load')) {
	/**
	 * Loads an entity's field values, as Drupal 7's field_attach_load() did.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param array $entities
	 *   The entities.
	 * @param string $age
	 *   Passed to the hooks; the current values are what is loaded.
	 * @param array<string, mixed> $options
	 *   Passed to the hooks.
	 */
	function field_attach_load(
		$entity_type,
		array $entities,
		$age = FIELD_LOAD_CURRENT,
		$options = [],
	): void {
		if (!DeclaredFields::load($entity_type, $entities)) {
			anachron_d7_field_attach_refusal('field_attach_load', $entity_type);
		} else {
			anachron_d7_field_load($entity_type, $entities, $age);
		}
		module_invoke_all('field_attach_load', $entity_type, $entities, $age, $options);
	}
}

if (!function_exists('anachron_d7_field_load')) {
	/**
	 * Runs each field module's hook_field_load() over loaded values, as Drupal 7 did.
	 *
	 * The hook finishes what storage returns; Commerce turns empty price data into an array there.
	 *
	 * @param string $entity_type
	 *   The entity type.
	 * @param array<int|string, object> $entities
	 *   The Drupal 7 entity objects, keyed by id.
	 * @param mixed $age
	 *   FIELD_LOAD_CURRENT or FIELD_LOAD_REVISION.
	 */
	function anachron_d7_field_load(string $entity_type, array $entities, mixed $age): void
	{
		$bundle_key = entity_get_info($entity_type)['entity keys']['bundle'] ?? '';
		$instances = [];
		foreach ($entities as $id => $entity) {
			$bundle =
				$bundle_key !== '' && !empty($entity->$bundle_key)
					? $entity->$bundle_key
					: $entity_type;
			foreach (field_info_instances($entity_type, $bundle) as $name => $instance) {
				$instances[$name][$id] = $instance;
			}
		}
		foreach ($instances as $name => $by_id) {
			$field = field_info_field($name);
			$function = ($field['module'] ?? '') . '_field_load';
			if ($field === null || !function_exists($function)) {
				continue;
			}
			$languages = [];
			foreach (array_keys($by_id) as $id) {
				foreach ((array) ($entities[$id]->$name ?? []) as $language => $values) {
					$languages[$language][$id] = $values;
				}
			}
			foreach ($languages as $language => $items) {
				$with = array_intersect_key($entities, $items);
				$function($entity_type, $with, $field, $by_id, $language, $items, $age);
				foreach ($items as $id => $values) {
					$entities[$id]->{$name}[$language] = $values;
				}
			}
		}
	}
}

if (!function_exists('_field_filter_items')) {
	/**
	 * Drops the empty values from a field's items, as Drupal 7's _field_filter_items() did.
	 *
	 * The field's module decides what is empty through {module}_field_is_empty(). When that hook is
	 * missing, an item is empty when every value in it is null or an empty string or array.
	 *
	 * @return list<mixed>
	 *   The remaining items, renumbered.
	 */
	function _field_filter_items($field, $items)
	{
		$function = $field['module'] . '_field_is_empty';
		foreach ((array) $items as $delta => $item) {
			$empty = function_exists($function)
				? $function($item, $field)
				: anachron_d7_item_is_empty($item);
			if ($empty) {
				unset($items[$delta]);
			}
		}
		return array_values($items);
	}
}

if (!function_exists('field_info_storage_types')) {
	/**
	 * Lists field storage types, as Drupal 7's field_info_storage_types() did.
	 *
	 * Drupal 11 stores every field in the SQL database, so the registry holds that one storage type.
	 * A name with no entry returns null, as Drupal 7 did.
	 */
	function field_info_storage_types($storage_type = null)
	{
		$types = [
			'field_sql_storage' => [
				'label' => t('Drupal SQL storage'),
				'description' => t('Stores fields in the local Drupal database.'),
				'settings' => [],
				'module' => 'field_sql_storage',
			],
		];
		return $storage_type === null ? $types : $types[$storage_type] ?? null;
	}
}

if (!function_exists('field_info_field_settings')) {
	/**
	 * Returns a field type's default field settings, as Drupal 7's field_info_field_settings() did.
	 */
	function field_info_field_settings($type)
	{
		$info = field_info_field_types($type);
		return $info['settings'] ?? [];
	}
}

if (!function_exists('field_info_instance_settings')) {
	/**
	 * Returns a field type's default instance settings, as Drupal 7's field_info_instance_settings() did.
	 */
	function field_info_instance_settings($type)
	{
		$info = field_info_field_types($type);
		return $info['instance_settings'] ?? [];
	}
}

if (!function_exists('field_info_widget_settings')) {
	/**
	 * Returns a widget type's default settings, as Drupal 7's field_info_widget_settings() did.
	 */
	function field_info_widget_settings($type)
	{
		$info = field_info_widget_types($type);
		return $info['settings'] ?? [];
	}
}

if (!function_exists('field_info_formatter_settings')) {
	/**
	 * Returns a formatter type's default settings, as Drupal 7's field_info_formatter_settings() did.
	 */
	function field_info_formatter_settings($type)
	{
		$info = field_info_formatter_types($type);
		return $info['settings'] ?? [];
	}
}

if (!function_exists('field_info_extra_fields')) {
	/**
	 * Lists a bundle's pseudo-fields, as Drupal 7's field_info_extra_fields() did.
	 *
	 * The pseudo-fields come from Drupal 11's extra field registry, which is keyed by context.
	 */
	function field_info_extra_fields($entity_type, $bundle, $context)
	{
		$extra = \Drupal::service('entity_field.manager')->getExtraFields($entity_type, $bundle);
		return $extra[$context] ?? [];
	}
}

if (!function_exists('field_info_max_weight')) {
	/**
	 * Returns the largest weight among a bundle's components, as Drupal 7's field_info_max_weight() did.
	 *
	 * Field weights and the weights other modules add through their hook are included. Pseudo-field
	 * weights are not, because field_info_extra_fields() has no data here.
	 */
	function field_info_max_weight($entity_type, $bundle, $context)
	{
		$weights = [];
		foreach (field_info_instances($entity_type, $bundle) as $instance) {
			if ($context === 'form') {
				$weights[] = $instance['widget']['weight'];
			} elseif (isset($instance['display'][$context]['weight'])) {
				$weights[] = $instance['display'][$context]['weight'];
			}
		}
		$weights = array_merge(
			$weights,
			module_invoke_all('field_info_max_weight', $entity_type, $bundle, $context),
		);
		anachron_d7_refuse_call('field_info_max_weight', 'pseudo-field weights are not included');
		return $weights ? max($weights) : null;
	}
}

if (!function_exists('field_get_display')) {
	/**
	 * Returns the display settings a field uses in a view mode, as Drupal 7's field_get_display() did.
	 */
	function field_get_display($instance, $view_mode, $entity)
	{
		$view_mode_settings = field_view_mode_settings(
			$instance['entity_type'],
			$instance['bundle'],
		);
		$actual_mode = !empty($view_mode_settings[$view_mode]['custom_settings'])
			? $view_mode
			: 'default';
		$display = $instance['display'][$actual_mode];
		$context = [
			'entity_type' => $instance['entity_type'],
			'field' => field_info_field($instance['field_name']),
			'instance' => $instance,
			'entity' => $entity,
			'view_mode' => $view_mode,
		];
		drupal_alter(
			['field_display', 'field_display_' . $instance['entity_type']],
			$display,
			$context,
		);
		return $display;
	}
}

if (!function_exists('field_extra_fields_get_display')) {
	/**
	 * Returns a bundle's pseudo-field display settings, as Drupal 7 did.
	 *
	 * Each pseudo-field gets the weight and visibility it has in the view mode's Drupal 11 display.
	 * field_extra_fields_display is altered afterwards, as Drupal 7 did.
	 */
	function field_extra_fields_get_display($entity_type, $bundle, $view_mode)
	{
		$display = \Drupal::service('entity_display.repository')->getViewDisplay(
			$entity_type,
			$bundle,
			$view_mode,
		);
		$displays = [];
		foreach (array_keys(field_info_extra_fields($entity_type, $bundle, 'display')) as $name) {
			$component = $display->getComponent((string) $name);
			$displays[$name] = [
				'weight' => $component['weight'] ?? 0,
				'visible' => $component !== null,
			];
		}
		$context = ['entity_type' => $entity_type, 'bundle' => $bundle, 'view_mode' => $view_mode];
		drupal_alter('field_extra_fields_display', $displays, $context);
		return $displays;
	}
}

if (!function_exists('field_view_value')) {
	/**
	 * Builds the render array of one field value, as Drupal 7's field_view_value() did.
	 *
	 * The item is put in a copy of the entity as the only value of the field, and the copy's field is
	 * rendered with the display settings. Returns the render array of that one item.
	 */
	function field_view_value(
		$entity_type,
		$entity,
		$field_name,
		$item,
		$display = [],
		$langcode = null,
	) {
		$object = anachron_d7_entity_of($entity);
		if (!($object instanceof ContentEntityInterface)) {
			return [];
		}
		if ($langcode !== null && $object->hasTranslation($langcode)) {
			$object = $object->getTranslation($langcode);
		}
		$copy = clone $object;
		$items = $copy->get($field_name);
		$items->setValue([$item]);
		$elements = \Drupal::entityTypeManager()
			->getViewBuilder($entity_type)
			->viewField($items, (array) $display);
		return $elements[0] ?? [];
	}
}

if (!function_exists('field_default_prepare_view')) {
	/**
	 * Runs each formatter module's prepare_view hook over a field's items, as Drupal 7 did.
	 *
	 * The items are grouped by the module of their display, the hook is called on each group, and the
	 * results are written back to $items.
	 */
	function field_default_prepare_view(
		$entity_type,
		$entities,
		$field,
		$instances,
		$langcode,
		&$items,
		$display,
	) {
		$modules = [];
		$grouped_entities = [];
		$grouped_instances = [];
		$grouped_displays = [];
		$grouped_items = [];
		foreach ($instances as $id => $instance) {
			$instance_display = is_string($display)
				? field_get_display($instance, $display, $entities[$id])
				: $display;
			if ($instance_display['type'] !== 'hidden') {
				$module = $instance_display['module'];
				$modules[$module] = $module;
				$grouped_entities[$module][$id] = $entities[$id];
				$grouped_instances[$module][$id] = $instance;
				$grouped_displays[$module][$id] = $instance_display;
				$grouped_items[$module][$id] = $items[$id] ?? [];
			}
		}
		foreach ($modules as $module) {
			$function = $module . '_field_formatter_prepare_view';
			if (!function_exists($function)) {
				continue;
			}
			$group = $grouped_items[$module];
			$function(
				$entity_type,
				$grouped_entities[$module],
				$field,
				$grouped_instances[$module],
				$langcode,
				$group,
				$grouped_displays[$module],
			);
			foreach ($group as $id => $item) {
				$items[$id] = $item;
			}
		}
	}
}

if (!function_exists('_field_invoke')) {
	/**
	 * Calls a field hook on one entity, as Drupal 7's _field_invoke() did.
	 *
	 * Delegates to _field_invoke_multiple() with the entity keyed by its ID, and returns that
	 * entity's results. A value with no entity behind it returns an empty list.
	 *
	 * @return array<mixed>
	 *   The results of the hook calls for this entity.
	 */
	function _field_invoke($op, $entity_type, $entity, &$a = null, &$b = null, $options = [])
	{
		$object = anachron_d7_entity_of($entity);
		if ($object === null) {
			return [];
		}
		$id = $object->id() ?? 0;
		$results = _field_invoke_multiple($op, $entity_type, [$id => $object], $a, $b, $options);
		return $results[$id] ?? [];
	}
}

if (!function_exists('_field_invoke_default')) {
	/**
	 * Calls field.module's version of a field hook on one entity, as Drupal 7's _field_invoke_default() did.
	 */
	function _field_invoke_default(
		$op,
		$entity_type,
		$entity,
		&$a = null,
		&$b = null,
		$options = [],
	) {
		$options['default'] = true;
		return _field_invoke($op, $entity_type, $entity, $a, $b, $options);
	}
}

if (!function_exists('field_attach_delete_revision')) {
	/**
	 * Deletes one revision's field data, as Drupal 7's field_attach_delete_revision() did.
	 *
	 * Drupal 11 keeps field data in the revision row, so the past revision is deleted through its
	 * storage. The current revision holds the entity itself and is not deleted; that call is recorded.
	 */
	function field_attach_delete_revision($entity_type, $entity)
	{
		$object = anachron_d7_entity_of($entity);
		if (!($object instanceof RevisionableInterface) || $object->isDefaultRevision()) {
			anachron_d7_refuse_call(
				'field_attach_delete_revision',
				'the current revision holds the entity and cannot be deleted',
			);
			return;
		}
		$storage = \Drupal::entityTypeManager()->getStorage($entity_type);
		if ($storage instanceof RevisionableStorageInterface) {
			$storage->deleteRevision($object->getRevisionId());
		}
	}
}

if (!function_exists('field_attach_load_revision')) {
	/**
	 * Loads field data for a revision onto entities, as Drupal 7's field_attach_load_revision() did.
	 *
	 * Each entity's field values are replaced with the values of its revision, read from the revision
	 * storage. Fields without field storage config (base fields) are left as they are.
	 */
	function field_attach_load_revision($entity_type, $entities, $options = [])
	{
		// the field tables of a declared type hold the current values only
		if (DeclaredFields::load($entity_type, $entities)) {
			return;
		}
		$storage = \Drupal::entityTypeManager()->getStorage($entity_type);
		if (!($storage instanceof RevisionableStorageInterface)) {
			return;
		}
		foreach ($entities as $entity) {
			$object = anachron_d7_entity_of($entity);
			$revision_id =
				$object instanceof RevisionableInterface
					? $object->getRevisionId()
					: $entity->vid ?? null;
			$revision = $revision_id === null ? null : $storage->loadRevision($revision_id);
			if (!($revision instanceof FieldableEntityInterface)) {
				continue;
			}
			foreach ($revision->getFieldDefinitions() as $name => $definition) {
				if (
					!(
						$definition->getFieldStorageDefinition() instanceof
						FieldStorageConfigInterface
					)
				) {
					continue;
				}
				$values = $revision->get($name)->getValue();
				if ($object instanceof FieldableEntityInterface) {
					$object->set($name, $values);
				} else {
					$entity->{$name} = [LANGUAGE_NONE => $values];
				}
			}
		}
	}
}

if (!function_exists('field_read_instance')) {
	/**
	 * Returns one field instance, as Drupal 7's field_read_instance() did.
	 *
	 * @return mixed
	 *   The instance, or false when there is none.
	 */
	function field_read_instance($entity_type, $field_name, $bundle, $include_additional = [])
	{
		$instances = field_read_instances(
			[
				'entity_type' => $entity_type,
				'field_name' => $field_name,
				'bundle' => $bundle,
			],
			$include_additional,
		);
		return $instances ? current($instances) : false;
	}
}

if (!function_exists('_field_language_suggestion')) {
	/**
	 * Picks the languages a field is read in, as Drupal 7's _field_language_suggestion() did.
	 *
	 * @return list<string>
	 *   The languages to read.
	 */
	function _field_language_suggestion($available_languages, $language_suggestion, $field_name)
	{
		if (!empty($language_suggestion)) {
			if (is_array($language_suggestion) && isset($language_suggestion[$field_name])) {
				$language_suggestion = $language_suggestion[$field_name];
			}
			if (in_array($language_suggestion, $available_languages)) {
				$available_languages = [$language_suggestion];
			}
		}
		return $available_languages;
	}
}

if (!function_exists('field_has_translation_handler')) {
	/**
	 * Tells whether an entity type can carry field translations.
	 *
	 * Drupal 7's field_has_translation_handler() did the same check.
	 *
	 * Drupal 11 has one translation system, so the handler name is not compared. A type is translatable
	 * when content_translation is enabled and the type is translatable.
	 */
	function field_has_translation_handler($entity_type, $handler = null): bool
	{
		if (!\Drupal::moduleHandler()->moduleExists('content_translation')) {
			return false;
		}
		$definition = \Drupal::entityTypeManager()->getDefinition($entity_type, false);
		return $definition !== null && $definition->isTranslatable();
	}
}

if (!function_exists('_options_get_options')) {
	/**
	 * Collects the options of a list field, as Drupal 7's options module did.
	 *
	 * The options come from the field's module hook when it has one, else from the possible options
	 * of the Drupal 11 field item list. Labels are stripped as the properties ask, optgroups are
	 * flattened unless asked for, and the empty option is added under the _none key.
	 */
	function _options_get_options($field, $instance, $properties, $entity_type, $entity)
	{
		$module = $field['module'] ?? '';
		if (module_hook($module, 'options_list')) {
			$options = (array) module_invoke(
				$module,
				'options_list',
				$field,
				$instance,
				$entity_type,
				$entity,
			);
		} else {
			$object = anachron_d7_entity_of($entity);
			$name = (string) ($field['field_name'] ?? '');
			$items =
				$object instanceof FieldableEntityInterface && $object->hasField($name)
					? $object->get($name)
					: null;
			$options =
				$items instanceof OptionsProviderInterface ? $items->getPossibleOptions() : [];
		}
		if (empty($properties['optgroups'])) {
			$flat = [];
			foreach ($options as $value => $label) {
				if (is_array($label)) {
					foreach ($label as $inner => $text) {
						$flat[$inner] = $text;
					}
				} else {
					$flat[$value] = $label;
				}
			}
			$options = $flat;
		}
		foreach ($options as $value => $label) {
			if (!empty($properties['strip_tags'])) {
				$options[$value] = strip_tags((string) $label);
			}
			if (!empty($properties['strip_tags_and_unescape'])) {
				$options[$value] = html_entity_decode(strip_tags((string) $label));
			}
		}
		if (!empty($properties['empty_option'])) {
			$options = ['_none' => $properties['empty_option']] + $options;
		}
		return $options;
	}
}

if (!function_exists('_update_7000_field_read_fields')) {
	/**
	 * Reads the field records that match the conditions, as Drupal 7's update helper did.
	 *
	 * Drupal 11 keeps fields as config, so the records are built from field storage config. The
	 * id is the crc32 of the storage id, as the isid is for styles. Drupal 7's per-field data
	 * (settings, cardinality, locked) is kept. The storage module is reported as field_sql_storage.
	 *
	 * @param array<string, mixed> $conditions
	 *   Column values the records must have.
	 * @param string $key
	 *   The column to key the result by.
	 *
	 * @return array<int|string, array<string, mixed>>
	 *   The matching records.
	 */
	function _update_7000_field_read_fields(array $conditions = [], $key = 'id')
	{
		$fields = [];
		$field_types = \Drupal::service('plugin.manager.field.field_type');
		foreach (FieldStorageConfig::loadMultiple() as $storage) {
			$field = [
				'id' => crc32($storage->id()),
				'field_name' => $storage->getName(),
				'type' => $storage->getType(),
				'module' => $field_types->getDefinition($storage->getType())['provider'],
				'active' => 1,
				'storage' => [
					'type' => 'field_sql_storage',
					'module' => 'field_sql_storage',
					'active' => 1,
				],
				'settings' => $storage->getSettings(),
				'cardinality' => $storage->getCardinality(),
				'locked' => $storage->isLocked() ? 1 : 0,
			];
			foreach ($conditions as $column => $value) {
				if (($field[$column] ?? null) != $value) {
					continue 2;
				}
			}
			$fields[$field[$key]] = $field;
		}
		return $fields;
	}
}

if (!function_exists('field_sync_field_status')) {
	/**
	 * Refreshes the active flags of fields, as Drupal 7's field_sync_field_status() did.
	 *
	 * Drupal 11 fields have no active or storage_active flag, and a field whose module is gone
	 * is not loaded, so there is nothing to refresh.
	 */
	function field_sync_field_status()
	{
		CompatibilityRecord::note(
			'field_sync_field_status()',
			CompatibilityRecord::CHANGED,
			'Drupal 11 fields have no active flag, so nothing is refreshed',
		);
	}
}

if (!function_exists('file_field_is_empty')) {
	/**
	 * Tells whether a Drupal 7 file item holds no file.
	 */
	function file_field_is_empty($item, $field): bool
	{
		return empty($item['fid']);
	}
}

if (!function_exists('image_field_is_empty')) {
	/**
	 * Tells whether a Drupal 7 image item holds no file.
	 */
	function image_field_is_empty($item, $field): bool
	{
		return empty($item['fid']);
	}
}

if (!function_exists('text_field_is_empty')) {
	/**
	 * Tells whether a Drupal 7 text item has neither text nor a summary.
	 */
	function text_field_is_empty($item, $field): bool
	{
		return (string) ($item['value'] ?? '') === '' && (string) ($item['summary'] ?? '') === '';
	}
}

if (!function_exists('number_field_is_empty')) {
	/**
	 * Tells whether a Drupal 7 number item has no value; zero is a value.
	 */
	function number_field_is_empty($item, $field): bool
	{
		return empty($item['value']) && (string) ($item['value'] ?? '') !== '0';
	}
}

if (!function_exists('list_field_is_empty')) {
	/**
	 * Tells whether a Drupal 7 list item has no value; zero is a value.
	 */
	function list_field_is_empty($item, $field): bool
	{
		return empty($item['value']) && (string) ($item['value'] ?? '') !== '0';
	}
}

if (!function_exists('taxonomy_field_is_empty')) {
	/**
	 * Tells whether a Drupal 7 term reference item names no term.
	 */
	function taxonomy_field_is_empty($item, $field): bool
	{
		return !is_array($item) || (empty($item['tid']) && (string) ($item['tid'] ?? '') !== '0');
	}
}

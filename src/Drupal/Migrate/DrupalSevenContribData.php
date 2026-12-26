<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Migrate;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\Display\EntityDisplayInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupflare\Anachron\Drupal\Entity\DeclaredFields;
use Drupflare\Anachron\Drupal\Entity\LegacyEntityTypes;

/**
 * Carries the Drupal 7 contrib tables, variables, fields and field values.
 *
 * Run after `DrupalSevenContent`, which makes the entities under their old ids, with the Drupal 7
 * database as a second connection. Nothing already on the site is overwritten.
 * On a fresh site, `$replace` lets the source win over what installing the modules put there.
 */
final class DrupalSevenContribData
{
	private const BATCH = 500;

	/**
	 * What the current run copied and left behind.
	 *
	 * @var array<string, array<string, int|string>>
	 */
	private array $report = [
		'tables' => [],
		'skipped' => [],
		'fields' => [],
		'variables' => [],
	];

	/**
	 * The form and view displays changed, saved once at the end.
	 *
	 * @var array<string, \Drupal\Core\Entity\Display\EntityDisplayInterface>
	 */
	private array $displays = [];

	/**
	 * Takes the Drupal 7 database and the site's.
	 */
	public function __construct(
		private readonly Connection $source,
		private readonly Connection $target,
		private readonly bool $replace = false,
	) {}

	/**
	 * Copies everything and says what was copied and what was not.
	 *
	 * @return array<string, array<string, int|string>>
	 *   Rows per table under `tables`, entities per field under `fields`, variables under
	 *   `variables`, and the reason for each thing left behind under `skipped`.
	 */
	public function carry(): array
	{
		$this->tables();
		$this->variables();
		$this->fields();
		return $this->report;
	}

	/**
	 * Copies the tables the installed Drupal 7 modules declare.
	 */
	private function tables(): void
	{
		$handler = \Drupal::moduleHandler();
		$paths = \Drupal::service('extension.list.module');
		foreach (array_keys($handler->getModuleList()) as $module) {
			if (!is_file(\Drupal::root() . '/' . $paths->getPath($module) . "/$module.info")) {
				continue;
			}
			$handler->loadInclude($module, 'install');
			foreach ((array) $handler->invoke($module, 'schema') as $table => $schema) {
				$this->table((string) $table, (array) $schema);
			}
		}
	}

	/**
	 * Copies the rows of one table that the site does not have yet.
	 *
	 * @param string $table
	 *   The table name.
	 * @param array<string, mixed> $schema
	 *   Its hook_schema() definition.
	 */
	private function table(string $table, array $schema): void
	{
		if (str_starts_with($table, 'cache')) {
			$this->report['skipped'][$table] = 'a cache table';
			return;
		}
		if (!$this->source->schema()->tableExists($table)) {
			$this->report['skipped'][$table] = 'not in the Drupal 7 database';
			return;
		}
		if (!$this->target->schema()->tableExists($table)) {
			$this->report['skipped'][$table] = 'not on the site';
			return;
		}
		$columns = array_values(
			array_filter(
				array_keys($schema['fields'] ?? []),
				fn(string $column): bool => $this->source->schema()->fieldExists($table, $column) &&
					$this->target->schema()->fieldExists($table, $column),
			),
		);
		$key = array_map(
			static fn(mixed $part): string => is_array($part) ? $part[0] : (string) $part,
			$schema['primary key'] ?? [],
		);
		if ($columns === []) {
			$this->report['skipped'][$table] = 'no column in common';
			return;
		}
		// rows an install made would collide by unique name, and source ids are referenced
		if ($this->replace) {
			$this->target->truncate($table)->execute();
		}
		// without a key there is no telling which rows are already there
		if ($key === [] && $this->count($table) > 0) {
			$this->report['skipped'][$table] = 'no primary key and the site has rows';
			return;
		}
		$copied = 0;
		$offset = 0;
		do {
			$query = $this->source->select($table, 't')->fields('t', $columns);
			foreach ($key === [] ? $columns : $key as $column) {
				$query->orderBy($column);
			}
			$rows = $query->range($offset, self::BATCH)->execute()->fetchAll(FetchAs::Associative);
			foreach ($rows as $row) {
				if (
					$key !== [] &&
					$this->exists($table, array_intersect_key($row, array_flip($key)))
				) {
					continue;
				}
				$this->target->insert($table)->fields($row)->execute();
				$copied++;
			}
			$offset += self::BATCH;
		} while (count($rows) === self::BATCH);
		$this->report['tables'][$table] = $copied;
	}

	/**
	 * Tells whether the site already has the row with these key values.
	 *
	 * @param string $table
	 *   The table name.
	 * @param array<string, mixed> $values
	 *   The primary key values.
	 */
	private function exists(string $table, array $values): bool
	{
		$query = $this->target->select($table, 't');
		$query->addExpression('1');
		foreach ($values as $column => $value) {
			$query->condition("t.$column", $value);
		}
		return $query->range(0, 1)->execute()->fetchField() !== false;
	}

	/**
	 * Counts the rows the site has in a table.
	 */
	private function count(string $table): int
	{
		return (int) $this->target->select($table)->countQuery()->execute()->fetchField();
	}

	/**
	 * Sets each Drupal 7 variable the site has no value for.
	 *
	 * Contrib settings live there.
	 */
	private function variables(): void
	{
		if (!$this->source->schema()->tableExists('variable')) {
			return;
		}
		$rows = $this->source
			->select('variable', 'v')
			->fields('v', ['name', 'value'])
			->execute();
		foreach ($rows as $row) {
			// the theme names are drupal 7's and may not exist here, so the site keeps its own
			$keep = !$this->replace || in_array($row->name, ['theme_default', 'admin_theme'], true);
			if ($keep && variable_get($row->name) !== null) {
				continue;
			}
			variable_set(
				$row->name,
				unserialize($row->value, ['allowed_classes' => [\stdClass::class]]),
			);
			$this->report['variables'][$row->name] = 1;
		}
	}

	/**
	 * Copies the values of every field instance the Drupal 7 site had.
	 */
	private function fields(): void
	{
		if (!$this->source->schema()->tableExists('field_config_instance')) {
			return;
		}
		// migrations earlier in this process made fields that cached definitions do not have
		\Drupal::service('plugin.cache_clearer')->clearCachedDefinitions();
		\Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
		drupal_static_reset();
		$query = $this->source->select('field_config_instance', 'i');
		$query->join('field_config', 'f', 'f.id = i.field_id');
		$query->fields('i', ['field_name', 'entity_type', 'bundle', 'data']);
		$query->addField('f', 'type');
		$query->addField('f', 'data', 'field_data');
		$query->addField('f', 'cardinality');
		$query->condition('i.deleted', 0)->condition('f.deleted', 0);
		foreach ($query->execute()->fetchAll() as $instance) {
			try {
				$this->field($instance);
			} catch (\Throwable $e) {
				$label = "$instance->entity_type.$instance->bundle.$instance->field_name";
				$this->report['skipped'][$label] = $e->getMessage();
			}
		}
		foreach ($this->displays as $id => $display) {
			try {
				$display->save();
			} catch (\Throwable $e) {
				$this->report['skipped']["display $id"] = $e->getMessage();
			}
		}
	}

	/**
	 * Shows the field with the widget and formatters Drupal 7 used, where the site has them.
	 *
	 * @param object $instance
	 *   The Drupal 7 instance row joined to its field.
	 */
	private function display(object $instance): void
	{
		$data = (array) unserialize($instance->data, ['allowed_classes' => false]);
		$modes = ['widget' => ['default' => $data['widget'] ?? []]];
		$modes['formatter'] = $data['display'] ?? [];
		foreach ($modes as $kind => $options) {
			foreach ($options as $mode => $component) {
				$display = $this->displayFor(
					$kind,
					$instance->entity_type,
					$instance->bundle,
					(string) $mode,
				);
				if (($component['type'] ?? 'hidden') === 'hidden') {
					$display->removeComponent($instance->field_name);
					continue;
				}
				$built = anachron_field_component($kind, $component['type'], [
					'weight' => (int) ($component['weight'] ?? 0),
				]);
				if ($kind === 'formatter') {
					$built['label'] = $component['label'] ?? 'above';
				}
				if (isset($built['type'])) {
					$defaults = \Drupal::service("plugin.manager.field.$kind")->getDefaultSettings(
						$built['type'],
					);
					$built['settings'] = array_intersect_key(
						(array) ($component['settings'] ?? []),
						$defaults,
					);
				}
				$display->setComponent($instance->field_name, $built);
			}
		}
	}

	/**
	 * Gives the form or view display of one bundle and mode, making it and the mode when missing.
	 */
	private function displayFor(
		string $kind,
		string $type,
		string $bundle,
		string $mode,
	): EntityDisplayInterface {
		$entity = $kind === 'widget' ? 'entity_form_display' : 'entity_view_display';
		$id = "$type.$bundle.$mode";
		if (isset($this->displays["$entity.$id"])) {
			return $this->displays["$entity.$id"];
		}
		$manager = \Drupal::entityTypeManager();
		if (
			$mode !== 'default' &&
			$manager->getStorage('entity_view_mode')->load("$type.$mode") === null
		) {
			$manager
				->getStorage('entity_view_mode')
				->create([
					'id' => "$type.$mode",
					'label' => $mode,
					'targetEntityType' => $type,
				])
				->save();
		}
		$display =
			$manager->getStorage($entity)->load($id) ??
			$manager->getStorage($entity)->create([
				'targetEntityType' => $type,
				'bundle' => $bundle,
				'mode' => $mode,
				'status' => true,
			]);
		assert($display instanceof EntityDisplayInterface);
		return $this->displays["$entity.$id"] = $display;
	}

	/**
	 * Writes the values of a field on the revisions before the current one.
	 *
	 * @param object $instance
	 *   The Drupal 7 instance row joined to its field.
	 */
	private function revisions(object $instance): void
	{
		$name = $instance->field_name;
		$type = $instance->entity_type;
		$table = "field_revision_$name";
		$storage = \Drupal::entityTypeManager()->getStorage($type);
		if (
			!($storage instanceof SqlContentEntityStorage) ||
			!$storage->getEntityType()->isRevisionable() ||
			!$this->source->schema()->tableExists($table)
		) {
			return;
		}
		$rows = $this->source
			->select($table, 't')
			->fields('t')
			->condition('entity_type', $type)
			->condition('bundle', $instance->bundle)
			->condition('deleted', 0)
			->orderBy('revision_id')
			->orderBy('delta')
			->execute();
		$values = [];
		foreach ($rows as $row) {
			$values[$row->revision_id][$row->language ?: LANGUAGE_NONE][] = $this->item(
				$name,
				$row,
			);
		}
		foreach ($values as $revisionId => $items) {
			$revision = $storage->loadRevision($revisionId);
			if (
				!($revision instanceof ContentEntityInterface) ||
				$revision->isDefaultRevision() ||
				!$revision->hasField($name)
			) {
				continue;
			}
			$definition = $revision->get($name)->getFieldDefinition();
			$revision->set($name, DeclaredFields::items($definition, $items));
			$this->saveField($storage, $revision, $name);
		}
	}

	/**
	 * Gives the columns of one Drupal 7 field row under their item names.
	 *
	 * @return array<string, mixed>
	 *   The item.
	 */
	private function item(string $name, object $row): array
	{
		$item = [];
		foreach ((array) $row as $column => $value) {
			if (str_starts_with($column, "{$name}_")) {
				$item[substr($column, strlen($name) + 1)] = $value;
			}
		}
		return $item;
	}

	/**
	 * Writes one field's tables without saving the entity.
	 *
	 * A save would run every module's hooks, and pathauto would add aliases the source lacks.
	 */
	private function saveField(
		SqlContentEntityStorage $storage,
		ContentEntityInterface $entity,
		string $name,
	): void {
		\Closure::bind(
			fn() => $this->saveToDedicatedTables($entity, true, [$name]),
			$storage,
			SqlContentEntityStorage::class,
		)();
	}

	/**
	 * Copies the values of one field instance.
	 *
	 * @param object $instance
	 *   The Drupal 7 instance row joined to its field.
	 */
	private function field(object $instance): void
	{
		$name = $instance->field_name;
		$type = $instance->entity_type;
		$label = "$type.$instance->bundle.$name";
		$table = "field_data_$name";
		if (!entity_get_info($type)) {
			$this->report['skipped'][$label] = 'the site has no such entity type';
			return;
		}
		if (!$this->source->schema()->tableExists($table)) {
			$this->report['skipped'][$label] = 'no stored values';
			return;
		}
		if (!$this->ensure($instance, $label)) {
			return;
		}
		$this->display($instance);
		$rows = $this->source
			->select($table, 't')
			->fields('t')
			->condition('entity_type', $type)
			->condition('bundle', $instance->bundle)
			->condition('deleted', 0)
			->orderBy('entity_id')
			->orderBy('delta')
			->execute();
		$values = [];
		foreach ($rows as $row) {
			$values[$row->entity_id][$row->language ?: LANGUAGE_NONE][] = $this->item($name, $row);
		}
		$written = 0;
		foreach ($values as $id => $items) {
			$written += (int) $this->value($type, $instance->bundle, $name, (int) $id, $items);
		}
		$this->report['fields'][$label] = $written;
		$this->revisions($instance);
	}

	/**
	 * Makes a field and its instance from Drupal 7's when the site has neither.
	 *
	 * @param object $instance
	 *   The Drupal 7 instance row joined to its field.
	 * @param string $label
	 *   The name the report uses.
	 *
	 * @return bool
	 *   False when no module provides the field type.
	 */
	private function ensure(object $instance, string $label): bool
	{
		if (field_info_instance($instance->entity_type, $instance->field_name, $instance->bundle)) {
			return true;
		}
		$field = (array) unserialize($instance->field_data, [
			'allowed_classes' => [\stdClass::class],
		]);
		$settings = (array) ($field['settings'] ?? []);
		$type = $instance->type;
		$bundles = [];
		if ($type === 'taxonomy_term_reference') {
			$bundles = array_column((array) ($settings['allowed_values'] ?? []), 'vocabulary');
			unset($settings['allowed_values']);
		}
		if ($type === 'entityreference') {
			$type = 'entity_reference';
			$bundles = array_values(
				(array) ($settings['handler_settings']['target_bundles'] ?? []),
			);
			$settings = ['target_type' => $settings['target_type'] ?? 'node'];
		}
		if ($type === 'image') {
			// drupal 7 named a default image by file id, drupal 11 by an array
			unset($settings['default_image']);
		}
		// a storage that targets a missing type breaks every later read of the entity type
		$target = $settings['target_type'] ?? null;
		if ($target !== null && !\Drupal::entityTypeManager()->hasDefinition($target)) {
			$this->report['skipped'][$label] = "the site has no $target entity type";
			return false;
		}
		if (!field_info_field($instance->field_name)) {
			if (
				!field_info_field_types($type) &&
				!\Drupal::service('plugin.manager.field.field_type')->hasDefinition(
					anachron_d7_field_type($type),
				)
			) {
				$this->report['skipped'][$label] = "no module provides the $instance->type type";
				return false;
			}
			field_create_field([
				'field_name' => $instance->field_name,
				'type' => $type,
				'cardinality' => (int) $instance->cardinality,
				'settings' => $settings,
				// without it the storage is made for node, which the site may not have
				'entity_type' => $instance->entity_type,
			]);
		}
		$data = (array) unserialize($instance->data, ['allowed_classes' => [\stdClass::class]]);
		$values = array_intersect_key(
			$data,
			array_flip(['label', 'description', 'required', 'settings']),
		);
		if ($bundles !== []) {
			$values['settings']['handler_settings']['target_bundles'] = array_combine(
				$bundles,
				$bundles,
			);
		}
		field_create_instance(
			[
				'field_name' => $instance->field_name,
				'entity_type' => $instance->entity_type,
				'bundle' => $instance->bundle,
			] + $values,
		);
		return true;
	}

	/**
	 * Writes one entity's values of one field, unless the site already has some.
	 *
	 * @param string $type
	 *   The entity type.
	 * @param string $bundle
	 *   The bundle.
	 * @param string $name
	 *   The field name.
	 * @param int $id
	 *   The entity id.
	 * @param array<string, list<array<string, mixed>>> $items
	 *   The Drupal 7 field array of one entity, by language then delta.
	 *
	 * @return bool
	 *   True when the values were written.
	 */
	private function value(string $type, string $bundle, string $name, int $id, array $items): bool
	{
		if (DeclaredFields::storage($type) !== null) {
			$keys = LegacyEntityTypes::find($type)['entity keys'];
			$object = (object) [$keys['id'] => $id];
			if ($keys['bundle'] !== '') {
				$object->{$keys['bundle']} = $bundle;
			}
			$stored = clone $object;
			DeclaredFields::load($type, [$id => $stored]);
			if (!empty($stored->$name)) {
				return false;
			}
			// load() sets every field, and writing those back would insert them twice
			$object->$name = $items;
			return DeclaredFields::write($type, $object, false);
		}
		// a cached entity keeps the field list it was built with, before this field was made
		$entity = \Drupal::entityTypeManager()->getStorage($type)->loadUnchanged($id);
		if (!($entity instanceof FieldableEntityInterface) || !$entity->hasField($name)) {
			$this->report['skipped']["$type.$name"] = 'the site\'s entity or field is missing';
			return false;
		}
		if (!$entity->get($name)->isEmpty()) {
			return false;
		}
		$definition = $entity->get($name)->getFieldDefinition();
		$entity->set($name, DeclaredFields::items($definition, $items));
		$storage = \Drupal::entityTypeManager()->getStorage($type);
		if (
			!($storage instanceof SqlContentEntityStorage) ||
			!($entity instanceof ContentEntityInterface)
		) {
			$this->report['skipped']["$type.$name"] = 'the type has no field tables';
			return false;
		}
		$this->saveField($storage, $entity, $name);
		$storage->resetCache([$id]);
		return true;
	}
}

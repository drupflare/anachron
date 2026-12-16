<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database\EntityTable;

use Drupal;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\Query\Condition;
use Drupal\Core\Database\Query\Merge;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupflare\Anachron\Drupal\Cache\LegacyTables;
use Drupflare\Anachron\Drupal\Database\LegacyEntityTables;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * A write builder on a Drupal 7 entity table, applied to the Drupal 11 entities behind it.
 *
 * Rows are selected through the view that reads the table, so a condition tests the Drupal 7
 * column. Each entity is loaded and saved, which fires its hooks and cache tags. A column with no
 * Drupal 11 field is recorded as refused and skipped; the rest of the write still applies.
 */
final class EntityTableWrite
{
	/**
	 * The entity type, its ID column, the bundle column for a new entity, and the writable columns.
	 *
	 * @var array<string, array{entity: string, id: string, bundle: ?string, fields: array<string, string>}>
	 */
	private const TABLES = [
		'node' => [
			'entity' => 'node',
			'id' => 'nid',
			'bundle' => 'type',
			'fields' => [
				'title' => 'title',
				'uid' => 'uid',
				'status' => 'status',
				'promote' => 'promote',
				'sticky' => 'sticky',
				'created' => 'created',
				'changed' => 'changed',
			],
		],
		'users' => [
			'entity' => 'user',
			'id' => 'uid',
			'bundle' => null,
			'fields' => [
				'name' => 'name',
				'mail' => 'mail',
				'status' => 'status',
				'created' => 'created',
				'access' => 'access',
				'login' => 'login',
				'timezone' => 'timezone',
				'init' => 'init',
				'language' => 'preferred_langcode',
			],
		],
	];

	/**
	 * The tests a row must pass to be changed.
	 */
	private readonly Condition $where;

	/**
	 * The values a merge inserts with the key, or the values to insert when no row matches.
	 *
	 * @var array<string, mixed>
	 */
	private array $insertFields = [];

	/**
	 * The values a merge updates a matching row with.
	 *
	 * @var array<string, mixed>
	 */
	private array $updateFields = [];

	/**
	 * The key a merge matches on.
	 *
	 * @var array<string, mixed>
	 */
	private array $key = [];

	/**
	 * The column names for rows added with values().
	 *
	 * @var list<string>
	 */
	private array $fieldNames = [];

	/**
	 * Rows to insert, in the order they were added.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $rows = [];

	/**
	 * The values set by fields() with named keys.
	 *
	 * @var array<string, mixed>
	 */
	private array $set = [];

	/**
	 * Whether a builder method was used that the entities cannot apply, which stops the write.
	 */
	private bool $unsupported = false;

	/**
	 * Starts a write on one entity table.
	 *
	 * @param string $table
	 *   The Drupal 7 table.
	 * @param string $kind
	 *   Insert, update, delete, merge or truncate.
	 */
	public function __construct(private readonly string $table, private readonly string $kind)
	{
		$this->where = Database::getConnection()->condition('AND');
	}

	/**
	 * Sets the columns of an insert, the values of an update, or both for a merge.
	 *
	 * With a list of names and a list of values, adds one row to an insert.
	 *
	 * @param array<int|string, mixed> $fields
	 *   Column values keyed by name, or a list of column names.
	 * @param list<mixed> $values
	 *   The values for the names in $fields, for one row.
	 *
	 * @return self
	 *   This builder.
	 */
	public function fields(array $fields = [], array $values = []): self
	{
		if ($values !== []) {
			$this->fieldNames = array_values($fields);
			return $this->values($values);
		}
		if (array_is_list($fields)) {
			$this->fieldNames = $fields;
		} else {
			$this->set = $fields;
		}
		return $this;
	}

	/**
	 * Adds one row to an insert, with the columns named by fields().
	 *
	 * @param list<mixed> $values
	 *   The values, in the order of the column names.
	 *
	 * @return self
	 *   This builder.
	 */
	public function values(array $values): self
	{
		$this->rows[] = array_combine($this->fieldNames, $values);
		return $this;
	}

	/**
	 * Sets the key a merge matches on, as a field and value or as an array of them.
	 *
	 * @param mixed $key
	 *   A field name, or an array of field names and values.
	 * @param mixed $value
	 *   The value, when $key is a field name.
	 *
	 * @return self
	 *   This builder.
	 */
	public function key(mixed $key, mixed $value = null): self
	{
		$keys = is_array($key) ? $key : [(string) $key => $value];
		foreach ($keys as $field => $fieldValue) {
			$this->key[(string) $field] = $fieldValue;
			$this->where->condition((string) $field, $fieldValue);
		}
		return $this;
	}

	/**
	 * Sets the values a merge inserts when no row matches.
	 *
	 * @param array<string, mixed> $fields
	 *   The values keyed by field.
	 *
	 * @return self
	 *   This builder.
	 */
	public function insertFields(array $fields): self
	{
		$this->insertFields = $fields;
		return $this;
	}

	/**
	 * Sets the values a merge updates a matching row with.
	 *
	 * @param array<string, mixed> $fields
	 *   The values keyed by field.
	 *
	 * @return self
	 *   This builder.
	 */
	public function updateFields(array $fields): self
	{
		$this->updateFields = $fields;
		return $this;
	}

	/**
	 * Adds a test, or a condition group from db_and() or db_or(), that rows must pass.
	 *
	 * @param mixed $field
	 *   The field name, or a condition group.
	 * @param mixed $value
	 *   The value, or a list for IN.
	 * @param string|null $operator
	 *   A comparison operator. It defaults to = for a value and IN for a list.
	 *
	 * @return self
	 *   This builder.
	 */
	public function condition(mixed $field, mixed $value = null, ?string $operator = null): self
	{
		if ($field instanceof Condition) {
			$this->where->condition($field);
		} else {
			$this->where->condition((string) $field, $value, $operator);
		}
		return $this;
	}

	/**
	 * Adds a test that the field is NULL.
	 *
	 * @param string $field
	 *   The field name.
	 *
	 * @return self
	 *   This builder.
	 */
	public function isNull(string $field): self
	{
		$this->where->isNull($field);
		return $this;
	}

	/**
	 * Adds a test that the field is not NULL.
	 *
	 * @param string $field
	 *   The field name.
	 *
	 * @return self
	 *   This builder.
	 */
	public function isNotNull(string $field): self
	{
		$this->where->isNotNull($field);
		return $this;
	}

	/**
	 * Refuses a builder method that the entities cannot apply, so the write changes nothing.
	 *
	 * @param string $method
	 *   The method the caller used.
	 * @param array<int, mixed> $arguments
	 *   The arguments it was given.
	 *
	 * @return self
	 *   This builder, so the chain still runs.
	 */
	public function __call(string $method, array $arguments): self
	{
		CompatibilityRecord::note(
			"db_{$this->kind}('{$this->table}')->$method()",
			CompatibilityRecord::REFUSED,
			"$method() has no Drupal 11 entity equivalent, so the write is not applied",
		);
		$this->unsupported = true;
		return $this;
	}

	/**
	 * Runs the write against the Drupal 11 entities.
	 *
	 * Insert returns the ID of the last entity created. Update and delete return the number of
	 * entities changed. Merge returns Merge::STATUS_UPDATE or Merge::STATUS_INSERT. A refused write
	 * returns 0.
	 *
	 * @return mixed
	 *   The result for the operation.
	 */
	public function execute(): mixed
	{
		if ($this->unsupported) {
			return 0;
		}
		if ($this->kind === 'truncate' || !isset(self::TABLES[$this->table])) {
			self::record($this->table, $this->kind);
			return 0;
		}
		$result = match ($this->kind) {
			'insert' => $this->insert(),
			'update' => $this->updateEntities($this->matchingIds(), $this->set),
			'delete' => $this->delete(),
			'merge' => $this->merge(),
			default => throw new \LogicException("Unknown entity table operation {$this->kind}."),
		};
		LegacyTables::write([$this->table]);
		return $result;
	}

	/**
	 * Runs a raw UPDATE or DELETE on an entity table, for the shapes EntityTableWriteSql reads.
	 *
	 * @param string $query
	 *   The query, with array placeholders already expanded.
	 * @param array<string, mixed> $args
	 *   The placeholder arguments, keyed with their colon.
	 *
	 * @return int
	 *   The number of entities changed, or 0 when the query is refused.
	 */
	public static function raw(string $query, array $args = []): int
	{
		try {
			$parsed = EntityTableWriteSql::parse($query, $args);
		} catch (\InvalidArgumentException $refused) {
			CompatibilityRecord::note(
				'db_query',
				CompatibilityRecord::REFUSED,
				$refused->getMessage(),
			);
			return 0;
		}
		$write = new self($parsed['table'], $parsed['kind']);
		$write->fields($parsed['set']);
		if ($parsed['where'] !== null) {
			$write->condition($parsed['where']);
		}
		return (int) $write->execute();
	}

	/**
	 * Records that a write to an entity table was refused.
	 */
	public static function record(string $table, string $kind): void
	{
		CompatibilityRecord::note(
			"db_{$kind}('$table')",
			CompatibilityRecord::REFUSED,
			"$table is a view of Drupal 11 entities, so a direct $kind is not applied",
		);
	}

	/**
	 * Creates an entity for each row added with values() or fields().
	 *
	 * @return int
	 *   The ID of the last entity created, or 0 when a row had no bundle.
	 */
	private function insert(): int
	{
		$rows = $this->set !== [] ? [...$this->rows, $this->set] : $this->rows;
		$id = 0;
		foreach ($rows as $row) {
			$id = $this->insertRow($row);
		}
		return $id;
	}

	/**
	 * Creates and saves the entity a row describes.
	 *
	 * @param array<string, mixed> $row
	 *   The Drupal 7 columns.
	 *
	 * @return int
	 *   The new entity's ID, or 0 when the row has no bundle.
	 */
	private function insertRow(array $row): int
	{
		$bundle = self::TABLES[$this->table]['bundle'];
		if ($bundle !== null && !isset($row[$bundle])) {
			$this->refuse("a new $this->table needs a $bundle, so no row was added");
			return 0;
		}
		$entity = $this->storage()->create($bundle === null ? [] : [$bundle => $row[$bundle]]);
		$this->assign($entity, $row, true);
		$entity->save();
		return (int) $entity->id();
	}

	/**
	 * Loads each entity and sets the values, then saves those that changed.
	 *
	 * @param list<int> $ids
	 *   The IDs of the entities to change.
	 * @param array<string, mixed> $values
	 *   The Drupal 7 columns to set.
	 *
	 * @return int
	 *   The number of entities saved.
	 */
	private function updateEntities(array $ids, array $values): int
	{
		if ($ids === []) {
			return 0;
		}
		$changed = 0;
		foreach ($this->storage()->loadMultiple($ids) as $entity) {
			if ($this->assign($entity, $values, false)) {
				$entity->save();
				$changed++;
			}
		}
		return $changed;
	}

	/**
	 * Deletes every matching entity. The anonymous user (uid 0) is never deleted.
	 *
	 * @return int
	 *   The number of entities deleted.
	 */
	private function delete(): int
	{
		$ids = array_filter($this->matchingIds(), static fn(int $id): bool => $id !== 0);
		if ($ids === []) {
			return 0;
		}
		$entities = $this->storage()->loadMultiple($ids);
		$this->storage()->delete($entities);
		return count($entities);
	}

	/**
	 * Updates the matching entities, or inserts the key and values when none matches.
	 *
	 * @return int
	 *   Merge::STATUS_UPDATE or Merge::STATUS_INSERT.
	 */
	private function merge(): int
	{
		$ids = $this->matchingIds();
		if ($ids !== []) {
			$this->updateEntities(
				$ids,
				$this->updateFields !== [] ? $this->updateFields : $this->set,
			);
			return Merge::STATUS_UPDATE;
		}
		$insert = $this->insertFields !== [] ? $this->insertFields : $this->set;
		$this->insertRow([...$this->key, ...$insert]);
		return Merge::STATUS_INSERT;
	}

	/**
	 * Sets the Drupal 11 fields for each Drupal 7 column that has one, and records the rest.
	 *
	 * @param EntityInterface $entity
	 *   The entity to change.
	 * @param array<string, mixed> $values
	 *   The Drupal 7 columns.
	 * @param bool $insert
	 *   Whether the entity is new, which allows the bundle column.
	 *
	 * @return bool
	 *   Whether any field was set.
	 */
	private function assign(EntityInterface $entity, array $values, bool $insert): bool
	{
		if (!($entity instanceof FieldableEntityInterface)) {
			$this->refuse("$this->table entities have no fields to set");
			return false;
		}
		$config = self::TABLES[$this->table];
		$applied = false;
		foreach ($values as $column => $value) {
			$column = (string) $column;
			if ($column === $config['bundle']) {
				if (!$insert) {
					$this->refuse("$column cannot change on an existing $this->table");
				}
				continue;
			}
			// the password field would hash a stored hash again unless pre_hashed is set.
			if ($column === 'pass') {
				if (self::isHash((string) $value)) {
					$entity->set('pass', ['value' => $value, 'pre_hashed' => true]);
					$applied = true;
				} else {
					$this->refuse('a plain password is not written, only an existing hash');
				}
				continue;
			}
			if (!isset($config['fields'][$column])) {
				$this->refuse("$this->table.$column has no Drupal 11 field, so it was not written");
				continue;
			}
			$entity->set($config['fields'][$column], $value);
			$applied = true;
		}
		return $applied;
	}

	/**
	 * The IDs of the entities whose Drupal 7 row matches the conditions.
	 *
	 * @return list<int>
	 *   The IDs, from the view of the table.
	 */
	private function matchingIds(): array
	{
		$db = Database::getConnection();
		$view = $db->select(LegacyEntityTables::select($db, $this->table), 'v');
		$view->addField('v', self::TABLES[$this->table]['id']);
		if ($this->where->count() > 0) {
			$view->condition($this->where);
		}
		return array_map('intval', $view->execute()->fetchCol());
	}

	/**
	 * Records a refused part of this write.
	 *
	 * @param string $detail
	 *   What was refused and why.
	 */
	private function refuse(string $detail): void
	{
		CompatibilityRecord::note(
			"db_{$this->kind}('{$this->table}')",
			CompatibilityRecord::REFUSED,
			$detail,
		);
	}

	/**
	 * The entity storage behind this table.
	 *
	 * @return EntityStorageInterface
	 *   The storage.
	 */
	private function storage(): EntityStorageInterface
	{
		return Drupal::entityTypeManager()->getStorage(self::TABLES[$this->table]['entity']);
	}

	/**
	 * Tells whether a value is a password hash that Drupal 11 can check, rather than a plain password.
	 *
	 * @param string $value
	 *   The value.
	 *
	 * @return bool
	 *   Whether the value starts with a phpass or bcrypt prefix.
	 */
	private static function isHash(string $value): bool
	{
		return preg_match('/^\$(?:[SPH]|2y)\$/', $value) === 1;
	}
}

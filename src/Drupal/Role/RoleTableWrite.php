<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Role;

use Drupal\Core\Database\Query\Condition;
use Drupal\Core\Database\Query\Merge;
use Drupflare\Anachron\Drupal\Cache\LegacyTables;

/**
 * An insert, update, delete, merge or truncate builder on a Drupal 7 role table.
 *
 * Each row written changes the Drupal 11 role or user entity behind it when execute() runs.
 */
final class RoleTableWrite
{
	/**
	 * Rows to insert, in the order they were added.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $rows = [];

	/**
	 * The column names for rows added with values().
	 *
	 * @var list<string>
	 */
	private array $fieldNames = [];

	/**
	 * The values set by fields() with named keys: the row to insert, or the values to update.
	 *
	 * @var array<string, mixed>
	 */
	private array $set = [];

	/**
	 * The key a merge matches on.
	 *
	 * @var array<string, mixed>
	 */
	private array $key = [];

	/**
	 * The values a merge inserts when no row matches. It falls back to the fields set by fields().
	 *
	 * @var array<string, mixed>
	 */
	private array $insertFields = [];

	/**
	 * The values a merge updates a matching row with. It falls back to the fields set by fields().
	 *
	 * @var array<string, mixed>
	 */
	private array $updateFields = [];

	/**
	 * The tests a row must pass to be changed.
	 */
	private readonly RoleTableConditions $where;

	/**
	 * Starts a write on one role table.
	 *
	 * @param string $table
	 *   The Drupal 7 role table.
	 * @param string $operation
	 *   Insert, update, delete, merge or truncate.
	 */
	public function __construct(private readonly string $table, private readonly string $operation)
	{
		$this->where = new RoleTableConditions();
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
			$this->key[$field] = $fieldValue;
			$this->where->add((string) $field, $fieldValue, '=');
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
	 * Adds a test, or a Drupal 11 condition group, that rows must pass.
	 *
	 * @param mixed $field
	 *   The field name, or a condition group from db_and() or db_or().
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
			$this->where->addGroup(RoleTableConditions::fromCondition($field));
			return $this;
		}
		$this->where->add((string) $field, $value, $operator ?? (is_array($value) ? 'IN' : '='));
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
		$this->where->add($field, null, 'IS NULL');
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
		$this->where->add($field, null, 'IS NOT NULL');
		return $this;
	}

	/**
	 * Runs the write against the Drupal 11 entities.
	 *
	 * Insert returns the role ID of the last role row, or null for another table. Update, delete and
	 * truncate return the number of rows changed. Merge returns Merge::STATUS_INSERT or
	 * Merge::STATUS_UPDATE.
	 *
	 * @return mixed
	 *   The result for the operation.
	 */
	public function execute(): mixed
	{
		$result = match ($this->operation) {
			'insert' => $this->insert(),
			'update' => $this->update($this->set),
			'delete', 'truncate' => $this->delete(),
			'merge' => $this->merge(),
			default => throw new \LogicException(
				"Unknown role table operation {$this->operation}.",
			),
		};
		LegacyTables::write([$this->table]);
		return $result;
	}

	/**
	 * Refuses a builder method that has no meaning over the Drupal 11 entities.
	 *
	 * @param string $method
	 *   The method the caller used.
	 * @param list<mixed> $arguments
	 *   The arguments it was given.
	 *
	 * @return never
	 *   Always throws.
	 */
	public function __call(string $method, array $arguments): never
	{
		throw new \BadFunctionCallException(
			"Drupal 7 role table builder method $method() has no Drupal 11 role table equivalent.",
		);
	}

	/**
	 * Inserts the rows added with values() and fields().
	 *
	 * @return string|null
	 *   The role ID of the last row, for a role table.
	 */
	private function insert(): ?string
	{
		return $this->insertRows($this->set !== [] ? [...$this->rows, $this->set] : $this->rows);
	}

	/**
	 * Inserts rows, giving each role row without an ID the machine name of its name.
	 *
	 * @param list<array<string, mixed>> $rows
	 *   The rows.
	 *
	 * @return string|null
	 *   The role ID of the last row, for a role table.
	 */
	private function insertRows(array $rows): ?string
	{
		$rid = null;
		foreach ($rows as $row) {
			if ($this->table === RoleTables::ROLE && !isset($row['rid'])) {
				$row['rid'] = RoleTables::machineId((string) ($row['name'] ?? ''));
			}
			RoleTables::insert($this->table, $row);
			$rid = $this->table === RoleTables::ROLE ? (string) $row['rid'] : null;
		}
		return $rid;
	}

	/**
	 * Updates every matching row.
	 *
	 * @param array<string, mixed> $values
	 *   The values to set.
	 *
	 * @return int
	 *   The number of rows matched.
	 */
	private function update(array $values): int
	{
		$matched = $this->matched();
		foreach ($matched as $row) {
			RoleTables::update($this->table, $row, $values);
		}
		return count($matched);
	}

	/**
	 * Deletes every matching row.
	 *
	 * @return int
	 *   The number of rows removed.
	 */
	private function delete(): int
	{
		$removed = 0;
		foreach ($this->matched() as $row) {
			if (RoleTables::delete($this->table, $row)) {
				$removed++;
			}
		}
		return $removed;
	}

	/**
	 * Updates the matching row, or inserts the key and values when none matches.
	 *
	 * @return int
	 *   Merge::STATUS_UPDATE or Merge::STATUS_INSERT.
	 */
	private function merge(): int
	{
		if ($this->matched() !== []) {
			$this->update($this->updateFields !== [] ? $this->updateFields : $this->set);
			return Merge::STATUS_UPDATE;
		}
		$insert = $this->insertFields !== [] ? $this->insertFields : $this->set;
		$this->insertRows([array_merge($this->key, $insert)]);
		return Merge::STATUS_INSERT;
	}

	/**
	 * The rows the tests match.
	 *
	 * @return list<array<string, mixed>>
	 *   The matching rows.
	 */
	private function matched(): array
	{
		return array_values(
			array_filter(
				RoleTables::rows($this->table, $this->where),
				fn(array $row) => $this->where->matches($row),
			),
		);
	}
}

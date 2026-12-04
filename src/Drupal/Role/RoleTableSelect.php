<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Role;

use Drupal\Core\Database\Query\Condition;
use Drupflare\Anachron\Drupal\Cache\LegacyTables;

/**
 * A select builder on a Drupal 7 role table. It answers from the Drupal 11 entities when it executes.
 *
 * Joins, expressions and grouping have no meaning over the entities, so calling them throws.
 */
final class RoleTableSelect
{
	/**
	 * The columns to return. Each has a field, or a literal value. Empty means every column.
	 *
	 * @var list<array{name: string, field?: string, value?: mixed}>
	 */
	private array $columns = [];

	/**
	 * The sort, first key first.
	 *
	 * @var list<array{field: string, direction: string}>
	 */
	private array $order = [];

	/**
	 * The tests a row must pass.
	 */
	private readonly RoleTableConditions $where;

	/**
	 * The start and length of the rows to return, or null for all of them.
	 *
	 * @var array{0: int, 1: int|null}|null
	 */
	private ?array $range = null;

	/**
	 * Whether execute() returns the row count instead of the rows.
	 */
	private bool $countOnly = false;

	/**
	 * Starts a select on one role table.
	 *
	 * @param string $table
	 *   The Drupal 7 role table.
	 */
	public function __construct(private readonly string $table)
	{
		$this->where = new RoleTableConditions();
	}

	/**
	 * Adds fields to return. With no names, every field of the table is returned.
	 *
	 * @param string|null $alias
	 *   The table alias the fields belong to, or null. It is not used.
	 * @param string[] $fields
	 *   The field names.
	 *
	 * @return self
	 *   This builder.
	 */
	public function fields(?string $alias, array $fields = []): self
	{
		foreach ($fields as $field) {
			$this->addField($alias, $field);
		}
		return $this;
	}

	/**
	 * Adds one field to return, optionally under another name.
	 *
	 * @param string|null $alias
	 *   The table alias the field belongs to, or null. It is not used.
	 * @param string $field
	 *   The field name.
	 * @param string|null $fieldAlias
	 *   The name to return the field under.
	 *
	 * @return self
	 *   This builder.
	 */
	public function addField(?string $alias, string $field, ?string $fieldAlias = null): self
	{
		$this->columns[] = ['name' => $fieldAlias ?? $field, 'field' => $field];
		return $this;
	}

	/**
	 * Adds a literal column, as `SELECT 1` does in a Drupal 7 raw query.
	 *
	 * @param string $name
	 *   The column name.
	 * @param mixed $value
	 *   The value every row gets.
	 *
	 * @return self
	 *   This builder.
	 */
	public function literal(string $name, mixed $value): self
	{
		$this->columns[] = ['name' => $name, 'value' => $value];
		return $this;
	}

	/**
	 * Adds a test, or a Drupal 11 condition group.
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
	 * Sorts the rows by a field. Later calls sort within the earlier ones.
	 *
	 * @param string $field
	 *   The field name.
	 * @param string $direction
	 *   ASC or DESC.
	 *
	 * @return self
	 *   This builder.
	 */
	public function orderBy(string $field, string $direction = 'ASC'): self
	{
		$this->order[] = ['field' => $field, 'direction' => strtoupper($direction)];
		return $this;
	}

	/**
	 * Limits the rows returned.
	 *
	 * @param int|null $from
	 *   The offset of the first row.
	 * @param int|null $length
	 *   The number of rows, or null for all of them.
	 *
	 * @return self
	 *   This builder.
	 */
	public function range(?int $from = null, ?int $length = null): self
	{
		$this->range = [(int) $from, $length];
		return $this;
	}

	/**
	 * Returns a builder that counts the matching rows, as Drupal 7's countQuery() did.
	 *
	 * @return self
	 *   A copy of this builder that returns the count in an expression column.
	 */
	public function countQuery(): self
	{
		$count = clone $this;
		$count->countOnly = true;
		return $count;
	}

	/**
	 * Runs the query against the Drupal 11 entities.
	 *
	 * @return RoleTableResult
	 *   The rows.
	 */
	public function execute(): RoleTableResult
	{
		LegacyTables::read([$this->table]);
		$rows = array_values(
			array_filter(
				RoleTables::rows($this->table, $this->where),
				fn(array $row) => $this->where->matches($row),
			),
		);
		if ($this->countOnly) {
			return new RoleTableResult([(object) ['expression' => count($rows)]]);
		}
		foreach (array_reverse($this->order) as $sort) {
			usort($rows, static function (array $a, array $b) use ($sort): int {
				$cmp = ($a[$sort['field']] ?? null) <=> ($b[$sort['field']] ?? null);
				return $sort['direction'] === 'DESC' ? -$cmp : $cmp;
			});
		}
		if ($this->range !== null) {
			[$from, $length] = $this->range;
			$rows = array_slice($rows, $from, $length);
		}
		return new RoleTableResult(array_map($this->project(...), $rows));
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
			"Drupal 7 role table select method $method() has no Drupal 11 role table equivalent.",
		);
	}

	/**
	 * Shapes a row as the selected columns.
	 *
	 * @param array<string, mixed> $row
	 *   The row the entities produced.
	 *
	 * @return \stdClass
	 *   The row with the selected columns, or every column when none were chosen.
	 */
	private function project(array $row): \stdClass
	{
		if ($this->columns === []) {
			return (object) $row;
		}
		$out = new \stdClass();
		foreach ($this->columns as $column) {
			$out->{$column['name']} = array_key_exists('value', $column)
				? $column['value']
				: $row[$column['field']] ?? null;
		}
		return $out;
	}
}

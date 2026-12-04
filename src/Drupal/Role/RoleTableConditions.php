<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Role;

use Drupal\Core\Database\Query\Condition;

/**
 * The conditions of a query on a Drupal 7 role table, tested against rows built from Drupal 11 entities.
 */
final class RoleTableConditions
{
	private const OPERATORS = [
		'=',
		'<>',
		'!=',
		'<',
		'<=',
		'>',
		'>=',
		'IN',
		'NOT IN',
		'LIKE',
		'IS NULL',
		'IS NOT NULL',
	];

	/**
	 * The tests and nested groups, joined by the conjunction.
	 *
	 * @var list<array{field?: string, operator?: string, value?: mixed, group?: self}>
	 */
	private array $items = [];

	/**
	 * Starts an empty group of tests.
	 *
	 * @param string $conjunction
	 *   AND or OR.
	 */
	public function __construct(private readonly string $conjunction = 'AND') {}

	/**
	 * Builds the conditions from a Drupal 11 condition group, as db_and() and db_or() return.
	 *
	 * @param Condition $condition
	 *   The condition group.
	 *
	 * @return self
	 *   The same tests in this class.
	 */
	public static function fromCondition(Condition $condition): self
	{
		$conditions = $condition->conditions();
		$group = new self(strtoupper((string) ($conditions['#conjunction'] ?? 'AND')));
		foreach ($conditions as $key => $entry) {
			if ($key === '#conjunction') {
				continue;
			}
			if ($entry['field'] instanceof Condition) {
				$group->addGroup(self::fromCondition($entry['field']));
				continue;
			}
			$operator = (string) ($entry['operator'] ?? '=');
			$group->add((string) $entry['field'], $entry['value'] ?? null, $operator);
		}
		return $group;
	}

	/**
	 * Adds a test on one field. A table alias in front of the field is dropped.
	 *
	 * @param string $field
	 *   The field, optionally prefixed by an alias.
	 * @param mixed $value
	 *   The value to compare with, or a list for IN.
	 * @param string $operator
	 *   A Drupal 11 comparison operator.
	 */
	public function add(string $field, mixed $value, string $operator): void
	{
		$operator = strtoupper(trim($operator));
		if (!in_array($operator, self::OPERATORS, true)) {
			throw new \BadFunctionCallException(
				"Drupal 7 role table condition operator $operator has no Drupal 11 role table equivalent.",
			);
		}
		if (str_contains($field, '.')) {
			$field = substr($field, strrpos($field, '.') + 1);
		}
		$this->items[] = ['field' => $field, 'operator' => $operator, 'value' => $value];
	}

	/**
	 * Adds a nested group, as a Drupal 11 condition group does.
	 *
	 * @param self $group
	 *   The group to nest.
	 */
	public function addGroup(self $group): void
	{
		$this->items[] = ['group' => $group];
	}

	/**
	 * Tells whether a row passes every test, or any test when the conjunction is OR.
	 *
	 * @param array<string, mixed> $row
	 *   The row to test.
	 *
	 * @return bool
	 *   Whether the row matches.
	 */
	public function matches(array $row): bool
	{
		if ($this->items === []) {
			return true;
		}
		foreach ($this->items as $item) {
			$pass = isset($item['group']) ? $item['group']->matches($row) : self::test($row, $item);
			if ($this->conjunction === 'OR' && $pass) {
				return true;
			}
			if ($this->conjunction !== 'OR' && !$pass) {
				return false;
			}
		}
		return $this->conjunction !== 'OR';
	}

	/**
	 * The values a top-level equality or IN test allows for a field.
	 *
	 * @param string $field
	 *   The field.
	 *
	 * @return list<mixed>|null
	 *   The allowed values, or null when no such test exists.
	 */
	public function allowedValues(string $field): ?array
	{
		if ($this->conjunction !== 'AND') {
			return null;
		}
		foreach ($this->items as $item) {
			if (($item['field'] ?? null) !== $field) {
				continue;
			}
			if ($item['operator'] === '=') {
				return [$item['value']];
			}
			if ($item['operator'] === 'IN' && is_array($item['value'])) {
				return array_values($item['value']);
			}
		}
		return null;
	}

	/**
	 * Tests one row against one field test.
	 *
	 * @param array<string, mixed> $row
	 *   The row.
	 * @param array{field: string, operator: string, value: mixed} $item
	 *   The test.
	 *
	 * @return bool
	 *   Whether the row passes.
	 */
	private static function test(array $row, array $item): bool
	{
		$actual = $row[$item['field']] ?? null;
		$text = $actual === null ? null : (string) $actual;
		$value = $item['value'];
		$members = array_map('strval', (array) $value);
		return match ($item['operator']) {
			'IS NULL' => $actual === null,
			'IS NOT NULL' => $actual !== null,
			'=' => $text !== null && $text === (string) $value,
			'<>', '!=' => $text === null || $text !== (string) $value,
			'<' => $actual !== null && $actual < $value,
			'<=' => $actual !== null && $actual <= $value,
			'>' => $actual !== null && $actual > $value,
			'>=' => $actual !== null && $actual >= $value,
			'IN' => $text !== null && in_array($text, $members, true),
			'NOT IN' => $text === null || !in_array($text, $members, true),
			'LIKE' => $text !== null && self::like($text, (string) $value),
			default => false,
		};
	}

	/**
	 * Tells whether a value matches a SQL LIKE pattern, ignoring case.
	 *
	 * @param string $actual
	 *   The value.
	 * @param string $pattern
	 *   The pattern, with % and _ wildcards.
	 *
	 * @return bool
	 *   Whether the value matches.
	 */
	private static function like(string $actual, string $pattern): bool
	{
		$regex = strtr(preg_quote($pattern, '/'), ['%' => '.*', '_' => '.']);
		return preg_match('/^' . $regex . '$/i', $actual) === 1;
	}
}

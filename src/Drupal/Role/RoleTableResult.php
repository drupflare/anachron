<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Role;

/**
 * The rows a read on a Drupal 7 role table returns, read with the fetch methods Drupal 7 callers use.
 */
final class RoleTableResult implements \Countable, \IteratorAggregate
{
	/**
	 * Index of the next row a fetch method returns.
	 */
	private int $cursor = 0;

	/**
	 * Wraps rows that a query has already shaped.
	 *
	 * @param list<\stdClass> $rows
	 *   The rows, already shaped as the Drupal 7 query selected them.
	 */
	public function __construct(private readonly array $rows) {}

	/**
	 * Returns the next row as an object, or false when none is left.
	 *
	 * @return \stdClass|false
	 *   The next row.
	 */
	public function fetchObject(): \stdClass|false
	{
		return $this->take() ?? false;
	}

	/**
	 * Returns the next row as an array, or false when none is left.
	 *
	 * @return array<string, mixed>|false
	 *   The next row, keyed by column.
	 */
	public function fetchAssoc(): array|false
	{
		$row = $this->take();
		return $row === null ? false : (array) $row;
	}

	/**
	 * Returns one column of the next row, or false when none is left.
	 *
	 * @param int $index
	 *   The position of the column.
	 *
	 * @return mixed
	 *   The column value.
	 */
	public function fetchField(int $index = 0): mixed
	{
		$row = $this->take();
		return $row === null ? false : array_values((array) $row)[$index] ?? false;
	}

	/**
	 * Returns one column of every remaining row.
	 *
	 * @param int $index
	 *   The position of the column.
	 *
	 * @return list<mixed>
	 *   The column values.
	 */
	public function fetchCol(int $index = 0): array
	{
		return array_map(
			static fn(\stdClass $row) => array_values((array) $row)[$index] ?? null,
			$this->rest(),
		);
	}

	/**
	 * Returns every remaining row.
	 *
	 * @return list<\stdClass>
	 *   The rows.
	 */
	public function fetchAll(): array
	{
		return $this->rest();
	}

	/**
	 * Returns every remaining row keyed by one of its columns.
	 *
	 * @param string $key
	 *   The column to key by.
	 *
	 * @return array<mixed, \stdClass>
	 *   The rows keyed by that column.
	 */
	public function fetchAllAssoc(string $key): array
	{
		$keyed = [];
		foreach ($this->rest() as $row) {
			$keyed[$row->$key] = $row;
		}
		return $keyed;
	}

	/**
	 * Returns every remaining row as a key and value pair, by column position.
	 *
	 * @param int $keyIndex
	 *   The position of the column used as the key.
	 * @param int $valueIndex
	 *   The position of the column used as the value.
	 *
	 * @return array<mixed, mixed>
	 *   The pairs.
	 */
	public function fetchAllKeyed(int $keyIndex = 0, int $valueIndex = 1): array
	{
		$keyed = [];
		foreach ($this->rest() as $row) {
			$values = array_values((array) $row);
			$keyed[$values[$keyIndex] ?? null] = $values[$valueIndex] ?? null;
		}
		return $keyed;
	}

	/**
	 * Returns the number of rows the query returned.
	 *
	 * @return int
	 *   The row count.
	 */
	public function rowCount(): int
	{
		return count($this->rows);
	}

	/**
	 * Returns the number of rows the query returned.
	 *
	 * @return int
	 *   The row count.
	 */
	public function count(): int
	{
		return count($this->rows);
	}

	/**
	 * Iterates over every remaining row.
	 *
	 * @return \ArrayIterator<int, \stdClass>
	 *   The rows.
	 */
	public function getIterator(): \ArrayIterator
	{
		return new \ArrayIterator($this->rest());
	}

	/**
	 * Returns the next row and moves the cursor past it.
	 *
	 * @return \stdClass|null
	 *   The row, or null when none is left.
	 */
	private function take(): ?\stdClass
	{
		$row = $this->rows[$this->cursor] ?? null;
		$this->cursor++;
		return $row;
	}

	/**
	 * Returns every row not yet fetched and moves the cursor to the end.
	 *
	 * @return list<\stdClass>
	 *   The remaining rows.
	 */
	private function rest(): array
	{
		$rest = array_slice($this->rows, $this->cursor);
		$this->cursor = count($this->rows);
		return $rest;
	}
}

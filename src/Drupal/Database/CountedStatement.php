<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal\Core\Database\Query\SelectInterface;

/**
 * The statement of a Drupal 7 select, which could report how many rows it matched.
 *
 * Drupal 11 refuses rowCount() on a select, and a driver that allows it may answer 0. The count
 * comes from a count query over the same select, run when rowCount() is called.
 *
 * @implements \IteratorAggregate<int, mixed>
 */
final class CountedStatement implements \IteratorAggregate
{
	/**
	 * The count, once read.
	 */
	private ?int $count = null;

	/**
	 * Wraps a statement.
	 *
	 * @param object $statement
	 *   The statement the select produced.
	 * @param \Drupal\Core\Database\Query\SelectInterface $select
	 *   The select that produced it.
	 */
	public function __construct(
		private readonly object $statement,
		private readonly SelectInterface $select,
	) {}

	/**
	 * Counts the rows the select matches.
	 */
	public function rowCount(): int
	{
		return $this->count ??= (int) $this->select->countQuery()->execute()->fetchField();
	}

	/**
	 * Iterates the rows of the wrapped statement.
	 */
	public function getIterator(): \Traversable
	{
		return $this->statement;
	}

	/**
	 * Forwards every other call to the wrapped statement.
	 *
	 * @param string $method
	 *   The statement method called.
	 * @param array<int, mixed> $arguments
	 *   Its arguments.
	 *
	 * @return mixed
	 *   The statement's answer.
	 */
	public function __call(string $method, array $arguments): mixed
	{
		return $this->statement->$method(...$arguments);
	}
}

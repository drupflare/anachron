<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\RowCountException;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Database\StatementInterface;

/**
 * The statement of a raw select, which answers rowCount() with the rows it returns.
 *
 * Drupal 11 refuses rowCount() on a select, and a driver that allows it may answer 0. The rows are
 * read into memory the first time rowCount() is called, so a statement that never asks for its
 * count runs exactly as the core statement does.
 *
 * @implements \IteratorAggregate<int, mixed>
 */
final class RawSelectStatement implements StatementInterface, \IteratorAggregate
{
	/**
	 * The rows read for rowCount(), replayed to every later read.
	 */
	private ?BufferedStatement $buffered = null;

	/**
	 * Whether a row has been read from the statement.
	 */
	private bool $read = false;

	/**
	 * The last fetch mode set, applied again to the rows read for rowCount().
	 *
	 * @var array{0: FetchAs|int, 1: string|int|null, 2: array<mixed>}|null
	 */
	private ?array $fetchMode = null;

	/**
	 * Wraps a statement the connection ran.
	 *
	 * @param \Drupal\Core\Database\StatementInterface $statement
	 *   The statement the select produced.
	 * @param \Drupal\Core\Database\Connection $connection
	 *   The connection that ran it.
	 */
	public function __construct(
		private readonly StatementInterface $statement,
		private readonly Connection $connection,
	) {}

	/**
	 * {@inheritdoc}
	 */
	public function execute(?array $args = [], array $options = [])
	{
		return $this->current()->execute($args, $options);
	}

	/**
	 * {@inheritdoc}
	 */
	public function getQueryString()
	{
		return $this->current()->getQueryString();
	}

	/**
	 * {@inheritdoc}
	 */
	public function getConnectionTarget(): string
	{
		return $this->current()->getConnectionTarget();
	}

	/**
	 * Returns the rows the select returns.
	 *
	 * @throws \Drupal\Core\Database\RowCountException
	 *   When a row was already read, because the rows left cannot give the total.
	 */
	public function rowCount(): int
	{
		if ($this->buffered === null) {
			if ($this->read) {
				throw new RowCountException(
					'rowCount() on a select must be called before a row is read',
				);
			}
			$this->buffered = new BufferedStatement(
				$this->connection,
				$this->statement->getQueryString(),
				$this->statement->fetchAll(FetchAs::Associative),
			);
			if ($this->fetchMode !== null) {
				$this->buffered->setFetchMode(...$this->fetchMode);
			}
		}
		return $this->buffered->rowCount();
	}

	/**
	 * {@inheritdoc}
	 */
	public function setFetchMode(FetchAs|int $mode, string|int|null $a1 = null, array $a2 = [])
	{
		$this->fetchMode = [$mode, $a1, $a2];
		return $this->current()->setFetchMode($mode, $a1, $a2);
	}

	/**
	 * {@inheritdoc}
	 */
	public function fetch(
		FetchAs|int|null $mode = null,
		$cursor_orientation = null,
		$cursor_offset = null,
	) {
		return $this->reading()->fetch($mode, $cursor_orientation, $cursor_offset);
	}

	/**
	 * {@inheritdoc}
	 */
	public function fetchField(int $index = 0)
	{
		return $this->reading()->fetchField($index);
	}

	/**
	 * {@inheritdoc}
	 */
	public function fetchObject(?string $class_name = null, array $constructor_arguments = [])
	{
		return $this->reading()->fetchObject($class_name, $constructor_arguments);
	}

	/**
	 * {@inheritdoc}
	 */
	public function fetchAssoc()
	{
		return $this->reading()->fetchAssoc();
	}

	/**
	 * {@inheritdoc}
	 */
	public function fetchAll(
		FetchAs|int|null $mode = null,
		?int $column_index = null,
		?array $constructor_arguments = null,
	) {
		return $this->reading()->fetchAll($mode, $column_index, $constructor_arguments);
	}

	/**
	 * {@inheritdoc}
	 */
	public function fetchCol(int $index = 0)
	{
		return $this->reading()->fetchCol($index);
	}

	/**
	 * {@inheritdoc}
	 */
	public function fetchAllKeyed(int $key_index = 0, int $value_index = 1)
	{
		return $this->reading()->fetchAllKeyed($key_index, $value_index);
	}

	/**
	 * {@inheritdoc}
	 */
	public function fetchAllAssoc(string $key, FetchAs|int|null $fetch = null)
	{
		return $this->reading()->fetchAllAssoc($key, $fetch);
	}

	/**
	 * Iterates the rows, from the buffer once rowCount() has read them.
	 */
	public function getIterator(): \Traversable
	{
		return $this->reading();
	}

	/**
	 * Forwards any other statement method, such as the deprecated fetchColumn().
	 *
	 * @param string $method
	 *   The statement method called.
	 * @param array<int, mixed> $arguments
	 *   Its arguments.
	 */
	public function __call(string $method, array $arguments): mixed
	{
		return $this->reading()->$method(...$arguments);
	}

	/**
	 * Returns the statement to read from, marking that a row is being read.
	 */
	private function reading(): StatementInterface
	{
		$this->read = true;
		return $this->current();
	}

	/**
	 * Returns the buffer once rowCount() has made one, otherwise the wrapped statement.
	 */
	private function current(): StatementInterface
	{
		return $this->buffered ?? $this->statement;
	}
}

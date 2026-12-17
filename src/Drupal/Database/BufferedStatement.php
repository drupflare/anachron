<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Database\Statement\PrefetchedResult;
use Drupal\Core\Database\Statement\StatementBase;

/**
 * A statement over rows already read from a select, so the rows can be counted and read again.
 *
 * Core's prefetching SQLite statement stores its rows the same way.
 */
final class BufferedStatement extends StatementBase
{
	/**
	 * Holds the rows read from a select.
	 *
	 * @param \Drupal\Core\Database\Connection $connection
	 *   The connection the select ran on.
	 * @param string $queryString
	 *   The select, as the statement reports it.
	 * @param array<int, array<string, mixed>> $rows
	 *   The rows, each keyed by column name.
	 */
	public function __construct(Connection $connection, string $queryString, array $rows)
	{
		parent::__construct($connection, $connection->getClientConnection(), $queryString, true);
		$this->result = new PrefetchedResult(
			FetchAs::Object,
			$this->fetchOptions,
			$rows,
			count($rows),
		);
		$this->markResultsetIterable(true);
	}

	/**
	 * {@inheritdoc}
	 */
	public function execute(?array $args = [], array $options = [])
	{
		return true;
	}
}

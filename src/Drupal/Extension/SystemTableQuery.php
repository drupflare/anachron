<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Database\Connection;

/**
 * A write builder on the legacy system table that applies the weights it wrote when it runs.
 */
final class SystemTableQuery
{
	/**
	 * Wraps a write builder.
	 *
	 * @param object $inner
	 *   The builder the connection returned.
	 * @param Connection $connection
	 *   The connection that holds the table.
	 */
	public function __construct(
		private readonly object $inner,
		private readonly Connection $connection,
	) {}

	/**
	 * Forwards a call to the builder and flushes weights after it executes.
	 *
	 * @param string $method
	 *   The builder method called.
	 * @param array<int, mixed> $arguments
	 *   Its arguments.
	 *
	 * @return mixed
	 *   The builder's answer, or this wrapper when the builder answered itself.
	 */
	public function __call(string $method, array $arguments): mixed
	{
		$result = $this->inner->$method(...$arguments);
		if ($method === 'execute') {
			SystemTable::flush($this->connection);
		}
		return $result === $this->inner ? $this : $result;
	}
}

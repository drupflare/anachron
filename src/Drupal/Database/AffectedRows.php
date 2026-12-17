<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

/**
 * The result of a raw write, which Drupal 7 callers read with rowCount().
 */
final class AffectedRows
{
	public function __construct(private readonly int $rows) {}

	/**
	 * Returns the number of rows the write changed.
	 */
	public function rowCount(): int
	{
		return $this->rows;
	}
}

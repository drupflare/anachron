<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Cache;

/**
 * Names the tables a Drupal 7 query string touches, which is what a cache tag is built from.
 *
 * Drupal 7 wrapped every table in braces, so the names come from there, joins and subselects
 * included. A query that names a table outside braces cannot be read this way and answers null,
 * which callers treat as an access they cannot tag.
 */
final class QueryTables
{
	/**
	 * Names the tables a query string touches.
	 *
	 * @return list<string>|null
	 *   The table names, or null when the query reads or writes a table without braces.
	 */
	public static function tables(string $sql): ?array
	{
		preg_match_all('/\{([A-Za-z0-9_]+)\}/', $sql, $found);
		$bare = preg_match(
			'/\b(?:from|join|into|update|table)\s+(?!\{|\(|dual\b|select\b)[A-Za-z_]/i',
			$sql,
		);
		if ($bare === 1) {
			return null;
		}
		return array_values(array_unique($found[1]));
	}

	/**
	 * Tells whether a query string writes.
	 */
	public static function isWrite(string $sql): bool
	{
		return preg_match(
			'/^\s*(insert|update|delete|replace|truncate|alter|drop|create)\b/i',
			$sql,
		) === 1;
	}
}

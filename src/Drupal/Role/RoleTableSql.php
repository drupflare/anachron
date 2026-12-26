<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Role;

/**
 * Answers the raw Drupal 7 queries that name a role table.
 *
 * Only the shapes Drupal 7 core and contrib use for these tables are read: a single-table SELECT
 * with literal, column or COUNT(*) fields, AND-joined comparisons, IN lists, NULL tests, ORDER BY and
 * LIMIT, and a single-table DELETE. Any other shape throws, naming the query.
 */
final class RoleTableSql
{
	private const NAMES = 'role|role_permission|users_roles';

	private const COMPARE = '/^(?:\w+\.)?(\w+)\s*(=|<>|!=|<=|>=|<|>|(?<=\s)LIKE(?=\s))\s*(:\w+(?:\[\])?|-?\d+|\'[^\']*\')$/i';

	private const IN = '/^(?:\w+\.)?(\w+)\s+(NOT\s+)?IN\s*\(\s*(:\w+(?:\[\])?)\s*\)$/i';

	private const NULL = '/^(?:\w+\.)?(\w+)\s+IS\s+(NOT\s+)?NULL$/i';

	/**
	 * Tells whether a query names a role table in braces.
	 *
	 * @param string $query
	 *   The query, with placeholders already expanded.
	 *
	 * @return bool
	 *   Whether the query names a role table.
	 */
	public static function mentions(string $query): bool
	{
		return preg_match('/\{(?:' . self::NAMES . ')\}/', $query) === 1;
	}

	/**
	 * Runs a query on a role table.
	 *
	 * @param string $query
	 *   The query.
	 * @param array<string, mixed> $args
	 *   The placeholder arguments, keyed with their colon.
	 * @param array{0: int, 1: int}|null $range
	 *   The offset and count from db_query_range(), or null.
	 *
	 * @return RoleTableResult|int
	 *   The rows of a SELECT, or the number of rows a DELETE removed.
	 */
	public static function run(
		string $query,
		array $args,
		?array $range = null,
	): RoleTableResult|int {
		$select =
			'/^\s*SELECT\s+(.+?)\s+FROM\s+\{(\w+)\}' .
			'(?:\s+(?:AS\s+)?(?!WHERE\b|ORDER\b|LIMIT\b)(\w+))?' .
			'(?:\s+WHERE\s+(.+?))?(?:\s+ORDER\s+BY\s+(?:\w+\.)?(\w+)(?:\s+(ASC|DESC))?)?' .
			'(?:\s+LIMIT\s+(\d+))?\s*$/is';
		if (preg_match($select, $query, $m) === 1) {
			return self::select($query, $m, $args, $range);
		}
		if (
			preg_match('/^\s*DELETE\s+FROM\s+\{(\w+)\}(?:\s+WHERE\s+(.+?))?\s*$/is', $query, $m) ===
				1 &&
			RoleTables::handles($m[1])
		) {
			$write = new RoleTableWrite($m[1], 'delete');
			if (($m[2] ?? '') !== '') {
				self::where($m[2], $args, $write);
			}
			return $write->execute();
		}
		throw self::refuse($query);
	}

	/**
	 * Builds and runs a SELECT on a role table.
	 *
	 * @param string $query
	 *   The query, for the refusal message.
	 * @param array<int, string> $m
	 *   The captured parts of the query.
	 * @param array<string, mixed> $args
	 *   The placeholder arguments.
	 * @param array{0: int, 1: int}|null $range
	 *   The range from db_query_range(), or null.
	 *
	 * @return RoleTableResult
	 *   The rows.
	 */
	private static function select(
		string $query,
		array $m,
		array $args,
		?array $range,
	): RoleTableResult {
		$unsupported = '/\b(JOIN|UNION|GROUP\s+BY|HAVING|DISTINCT)\b/i';
		if (!RoleTables::handles($m[2]) || preg_match($unsupported, $query) === 1) {
			throw self::refuse($query);
		}
		$select = new RoleTableSelect($m[2]);
		$columns = trim($m[1]);
		if (preg_match('/^COUNT\(\s*\*\s*\)$/i', $columns) === 1) {
			$select = $select->countQuery();
		} elseif ($columns !== '*') {
			foreach (explode(',', $columns) as $column) {
				$column = trim($column);
				if (preg_match('/^\d+$/', $column) === 1) {
					$select->literal($column, (int) $column);
				} elseif (preg_match('/^(?:\w+\.)?(\w+)(?:\s+AS\s+(\w+))?$/i', $column, $c) === 1) {
					$select->addField(null, $c[1], $c[2] ?? null);
				} else {
					throw self::refuse($query);
				}
			}
		}
		if (($m[4] ?? '') !== '') {
			self::where($m[4], $args, $select);
		}
		if (($m[5] ?? '') !== '') {
			$select->orderBy($m[5], strtoupper($m[6] ?? '') === 'DESC' ? 'DESC' : 'ASC');
		}
		if ($range !== null) {
			$select->range($range[0], $range[1]);
		} elseif (($m[7] ?? '') !== '') {
			$select->range(0, (int) $m[7]);
		}
		return $select->execute();
	}

	/**
	 * Adds the AND-joined tests of a WHERE clause to a builder.
	 *
	 * @param string $where
	 *   The clause, without the WHERE keyword.
	 * @param array<string, mixed> $args
	 *   The placeholder arguments.
	 * @param RoleTableSelect|RoleTableWrite $builder
	 *   The builder to add the tests to.
	 */
	private static function where(
		string $where,
		array $args,
		RoleTableSelect|RoleTableWrite $builder,
	): void {
		foreach (preg_split('/\s+AND\s+/i', $where) ?: [] as $test) {
			$test = trim($test);
			if (preg_match(self::COMPARE, $test, $c) === 1) {
				$builder->condition($c[1], self::value($c[3], $args), strtoupper($c[2]));
			} elseif (preg_match(self::IN, $test, $c) === 1) {
				$builder->condition(
					$c[1],
					self::value($c[3], $args),
					trim($c[2]) !== '' ? 'NOT IN' : 'IN',
				);
			} elseif (preg_match(self::NULL, $test, $c) === 1) {
				if (trim($c[2]) !== '') {
					$builder->isNotNull($c[1]);
				} else {
					$builder->isNull($c[1]);
				}
			} else {
				throw new \BadFunctionCallException(
					"Drupal 7 role table query condition \"$test\" has no Drupal 11 role table equivalent.",
				);
			}
		}
	}

	/**
	 * Reads the value of a placeholder, a quoted string or an integer literal.
	 *
	 * @param string $token
	 *   The token from the query.
	 * @param array<string, mixed> $args
	 *   The placeholder arguments.
	 *
	 * @return mixed
	 *   The value.
	 */
	private static function value(string $token, array $args): mixed
	{
		if ($token[0] === ':') {
			if (!array_key_exists($token, $args)) {
				throw new \InvalidArgumentException(
					"Placeholder $token has no argument in a Drupal 7 role table query.",
				);
			}
			return $args[$token];
		}
		if ($token[0] === "'") {
			return substr($token, 1, -1);
		}
		return (int) $token;
	}

	/**
	 * Builds the exception for a query shape that has no role table equivalent.
	 *
	 * @param string $query
	 *   The query.
	 *
	 * @return \BadFunctionCallException
	 *   The exception to throw.
	 */
	private static function refuse(string $query): \BadFunctionCallException
	{
		return new \BadFunctionCallException(
			"Drupal 7 role table query shape has no Drupal 11 role table equivalent: $query",
		);
	}
}

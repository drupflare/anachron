<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database\EntityTable;

use Drupal\Core\Database\Database;
use Drupal\Core\Database\Query\Condition;

/**
 * Reads the raw UPDATE and DELETE queries that name an entity table.
 *
 * An UPDATE sets literal, placeholder or quoted values on one table; a DELETE removes rows from one
 * table. The WHERE clause takes AND-joined comparisons, IN lists and NULL tests. Any other shape
 * throws, naming the query, and EntityTableWrite::raw() records it as refused.
 */
final class EntityTableWriteSql
{
	private const VALUE = '(:\w+|-?\d+|\'[^\']*\')';

	/**
	 * Reads a raw write query.
	 *
	 * @param string $query
	 *   The query.
	 * @param array<string, mixed> $args
	 *   The placeholder arguments, keyed with their colon.
	 *
	 * @return array{kind: string, table: string, set: array<string, mixed>, where: ?Condition}
	 *   The operation, the table, the values an update sets, and the conditions (null for none).
	 *
	 * @throws \InvalidArgumentException
	 *   When the query has a shape with no Drupal 11 entity equivalent.
	 */
	public static function parse(string $query, array $args): array
	{
		$update = '/^\s*UPDATE\s+\{(\w+)\}\s+SET\s+(.+?)(?:\s+WHERE\s+(.+?))?\s*$/is';
		if (preg_match($update, $query, $m) === 1) {
			$set = [];
			foreach (preg_split('/,\s*(?=\w+\s*=)/', trim($m[2])) ?: [] as $assign) {
				if (preg_match('/^(\w+)\s*=\s*' . self::VALUE . '$/', trim($assign), $a) !== 1) {
					throw self::refuse(
						$query,
						'a SET value is not a column, a placeholder or a literal',
					);
				}
				$set[$a[1]] = self::value($a[2], $args, $query);
			}
			return [
				'kind' => 'update',
				'table' => $m[1],
				'set' => $set,
				'where' => self::where($m[3] ?? '', $args, $query),
			];
		}
		if (
			preg_match('/^\s*DELETE\s+FROM\s+\{(\w+)\}(?:\s+WHERE\s+(.+?))?\s*$/is', $query, $m) ===
			1
		) {
			return [
				'kind' => 'delete',
				'table' => $m[1],
				'set' => [],
				'where' => self::where($m[2] ?? '', $args, $query),
			];
		}
		throw self::refuse($query, 'only a single-table UPDATE or DELETE is read');
	}

	/**
	 * Builds the AND-joined tests of a WHERE clause.
	 *
	 * @param string $clause
	 *   The clause, without the WHERE keyword. Empty for no conditions.
	 * @param array<string, mixed> $args
	 *   The placeholder arguments.
	 * @param string $query
	 *   The query, for the refusal message.
	 *
	 * @return Condition|null
	 *   The conditions, or null when the clause is empty.
	 */
	private static function where(string $clause, array $args, string $query): ?Condition
	{
		if ($clause === '') {
			return null;
		}
		$group = Database::getConnection()->condition('AND');
		foreach (preg_split('/\s+AND\s+/i', $clause) ?: [] as $test) {
			$test = trim($test);
			if (
				preg_match(
					'/^(?:\w+\.)?(\w+)\s*(=|<>|!=|<=|>=|<|>)\s*' . self::VALUE . '$/',
					$test,
					$c,
				) === 1
			) {
				$operator = $c[2] === '!=' ? '<>' : $c[2];
				$group->condition($c[1], self::value($c[3], $args, $query), $operator);
			} elseif (
				preg_match('/^(?:\w+\.)?(\w+)\s+(NOT\s+)?IN\s*\((.+)\)$/i', $test, $c) === 1
			) {
				$values = [];
				foreach (explode(',', $c[3]) as $token) {
					$values[] = self::value(trim($token), $args, $query);
				}
				$group->condition($c[1], $values, trim($c[2]) !== '' ? 'NOT IN' : 'IN');
			} elseif (preg_match('/^(?:\w+\.)?(\w+)\s+IS\s+(NOT\s+)?NULL$/i', $test, $c) === 1) {
				if (trim($c[2]) !== '') {
					$group->isNotNull($c[1]);
				} else {
					$group->isNull($c[1]);
				}
			} else {
				throw self::refuse(
					$query,
					"the condition \"$test\" is not a comparison, IN list or NULL test",
				);
			}
		}
		return $group;
	}

	/**
	 * Reads the value of a placeholder, a quoted string or an integer literal.
	 *
	 * @param string $token
	 *   The token from the query.
	 * @param array<string, mixed> $args
	 *   The placeholder arguments.
	 * @param string $query
	 *   The query, for the refusal message.
	 *
	 * @return mixed
	 *   The value.
	 */
	private static function value(string $token, array $args, string $query): mixed
	{
		if (preg_match('/^' . self::VALUE . '$/', $token) !== 1) {
			throw self::refuse(
				$query,
				"\"$token\" is not a placeholder, a quoted string or an integer",
			);
		}
		if ($token[0] === ':') {
			if (!array_key_exists($token, $args)) {
				throw self::refuse($query, "placeholder $token has no argument");
			}
			return $args[$token];
		}
		if ($token[0] === "'") {
			return substr($token, 1, -1);
		}
		return (int) $token;
	}

	/**
	 * Builds the exception for a query with no Drupal 11 entity equivalent.
	 *
	 * @param string $query
	 *   The query.
	 * @param string $reason
	 *   Why the query was refused.
	 *
	 * @return \InvalidArgumentException
	 *   The exception to throw.
	 */
	private static function refuse(string $query, string $reason): \InvalidArgumentException
	{
		return new \InvalidArgumentException(
			"Drupal 7 entity table query has no Drupal 11 entity equivalent ($reason): $query",
		);
	}
}

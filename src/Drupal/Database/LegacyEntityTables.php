<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\Query\SelectInterface;
use Drupflare\Anachron\Drupal\Database\EntityTable\CommentTable;
use Drupflare\Anachron\Drupal\Database\EntityTable\NodeRevisionTable;
use Drupflare\Anachron\Drupal\Database\EntityTable\NodeTable;
use Drupflare\Anachron\Drupal\Database\EntityTable\SessionsTable;
use Drupflare\Anachron\Drupal\Database\EntityTable\TermTables;
use Drupflare\Anachron\Drupal\Database\EntityTable\UsersTable;
use LogicException;

/**
 * Answers a Drupal 7 query on an entity table through a subselect of the Drupal 11 tables.
 *
 * Every table an EntityTableViewInterface serves is read through its select: a builder on the table gets
 * the select as its source, a join gets it as the joined source, and a raw query has the braced
 * name replaced by the select in parentheses, keeping the alias the query gave it. This follows
 * the url_alias table in UrlAlias, with one class per entity family so each can be tested alone.
 */
final class LegacyEntityTables
{
	private const VIEWS = [
		NodeTable::class,
		UsersTable::class,
		NodeRevisionTable::class,
		CommentTable::class,
		TermTables::class,
		SessionsTable::class,
	];

	private const KEYWORDS =
		'WHERE|LEFT|RIGHT|INNER|OUTER|CROSS|FULL|NATURAL|JOIN|ON|USING|ORDER|' .
		'GROUP|HAVING|LIMIT|UNION|EXCEPT|INTERSECT|FOR|WINDOW';

	/**
	 * Maps each served table to the class that serves it.
	 *
	 * @var array<string, class-string<EntityTableViewInterface>>|null
	 */
	private static ?array $map = null;

	/**
	 * Tells whether a table is answered by a view.
	 */
	public static function handles(string $table): bool
	{
		return isset(self::map()[$table]);
	}

	/**
	 * Names the entity type behind a served table, or null for any other table.
	 */
	public static function entityType(string $table): ?string
	{
		$class = self::map()[$table] ?? null;
		return $class === null ? null : $class::tables()[$table];
	}

	/**
	 * Builds the select that has the Drupal 7 columns of a served table.
	 */
	public static function select(Connection $db, string $table): SelectInterface
	{
		$class = self::map()[$table] ?? null;
		if ($class === null) {
			throw new LogicException("No entity table view serves $table.");
		}
		return $class::select($db, $table);
	}

	/**
	 * Tells whether a query names a served table in braces.
	 */
	public static function mentions(string $query): bool
	{
		return preg_match('/\{(?:' . self::names() . ')\}/i', $query) === 1;
	}

	/**
	 * Tells whether a query writes to a served table, which reads cannot answer.
	 */
	public static function writesTo(string $query): bool
	{
		return preg_match(
			'/^\s*(?:insert\s+into|replace\s+into|update|delete\s+from|truncate(?:\s+table)?)\s+\{(?:' .
				self::names() .
				')\}/i',
			$query,
		) === 1;
	}

	/**
	 * Replaces each served table in a query with its select, keeping the alias the query gave it.
	 */
	public static function rewrite(string $query): string
	{
		if (!self::mentions($query)) {
			return $query;
		}
		$db = Database::getConnection();
		$pattern =
			'/\{(' . self::names() . ')\}(?:\s+(?:AS\s+)?(?!(?:' . self::KEYWORDS . ')\b)(\w+))?/i';
		return (string) preg_replace_callback(
			$pattern,
			static function (array $m) use ($db): string {
				$select = self::select($db, strtolower($m[1]));
				if ($select->getArguments() !== []) {
					throw new LogicException("The view of $m[1] uses placeholders.");
				}
				return '(' . $select . ') AS ' . ($m[2] ?? $m[1]);
			},
			$query,
		);
	}

	/**
	 * Drops what was remembered about the views.
	 */
	public static function forget(): void
	{
		self::$map = null;
	}

	/**
	 * Builds the regular expression alternatives that match a served table name.
	 */
	private static function names(): string
	{
		$names = array_map('preg_quote', array_keys(self::map()));
		return $names === [] ? '(?!)' : implode('|', $names);
	}

	/**
	 * Maps each served table to its view class, listing the classes that exist once.
	 *
	 * @return array<string, class-string<EntityTableViewInterface>>
	 *   The view class by table name.
	 */
	private static function map(): array
	{
		if (self::$map === null) {
			self::$map = [];
			foreach (self::VIEWS as $class) {
				if (!class_exists($class)) {
					continue;
				}
				foreach (array_keys($class::tables()) as $table) {
					self::$map[$table] = $class;
				}
			}
		}
		return self::$map;
	}
}

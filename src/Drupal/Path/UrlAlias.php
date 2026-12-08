<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Path;

use Drupal;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;

/**
 * Presents Drupal 11's path_alias table as Drupal 7's url_alias table.
 *
 * Every read swaps the table for a subquery over path_alias with the Drupal 7 columns, so no
 * schema change is needed and a read sees every alias core saved. A view would need DDL, and a
 * driver that buffers a transaction cannot see DDL run inside it. Writes go through
 * UrlAliasDelete and path_save(), which use the path_alias entity.
 */
final class UrlAlias
{
	public const TABLE = 'url_alias';

	private const SUBQUERY =
		'(SELECT id AS pid, SUBSTR(path, 2) AS source, SUBSTR(alias, 2) AS alias, ' .
		'langcode AS language FROM {path_alias} WHERE status = 1)';

	private const KEYWORDS =
		'WHERE|LEFT|RIGHT|INNER|OUTER|CROSS|FULL|NATURAL|JOIN|ON|USING|ORDER|' .
		'GROUP|HAVING|LIMIT|UNION|EXCEPT|INTERSECT|FOR|WINDOW';

	/**
	 * Tells whether a query names the table.
	 */
	public static function mentions(string $query): bool
	{
		return str_contains($query, '{' . self::TABLE . '}');
	}

	/**
	 * Replaces each `{url_alias}` in a query with the subquery, keeping the alias the query gave it.
	 */
	public static function rewrite(string $query): string
	{
		if (!self::mentions($query)) {
			return $query;
		}
		$pattern = '/\{url_alias\}(?:\s+(?:AS\s+)?(?!(?:' . self::KEYWORDS . ')\b)(\w+))?/i';
		return (string) preg_replace_callback(
			$pattern,
			static fn(array $m) => self::SUBQUERY . ' AS ' . ($m[1] ?? self::TABLE),
			$query,
		);
	}

	/**
	 * Builds the subquery as a select, for a builder that names the table.
	 */
	public static function select(Connection $connection): SelectInterface
	{
		$select = $connection->select('path_alias', 'pa');
		$select->addField('pa', 'id', 'pid');
		$select->addExpression('SUBSTR(pa.path, 2)', 'source');
		$select->addExpression('SUBSTR(pa.alias, 2)', 'alias');
		$select->addField('pa', 'langcode', 'language');
		$select->condition('pa.status', 1);
		return $select;
	}

	/**
	 * Deletes aliases by the url_alias columns, through the entity storage.
	 *
	 * @param array<int, array{0: string, 1: mixed, 2: string|null}> $conditions
	 *   Field, value and operator of each condition.
	 *
	 * @return int
	 *   The number of aliases deleted.
	 */
	public static function delete(Connection $connection, array $conditions): int
	{
		$select = $connection->select(self::select($connection), 'ua')->fields('ua', ['pid']);
		foreach ($conditions as [$field, $value, $operator]) {
			$select->condition($field, $value, $operator);
		}
		$ids = $select->execute()->fetchCol();
		if ($ids === []) {
			return 0;
		}
		$storage = Drupal::entityTypeManager()->getStorage('path_alias');
		$storage->delete($storage->loadMultiple($ids));
		return count($ids);
	}
}

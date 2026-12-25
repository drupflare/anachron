<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database as CoreDb;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Database\SupportsTemporaryTablesInterface;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheCollector;
use Drupflare\Anachron\Drupal\Cache\LegacyTables;
use Drupflare\Anachron\Drupal\Cache\QueryTables;
use Drupflare\Anachron\Drupal\Cache\TrackedQuery;
use Drupflare\Anachron\Drupal\Database\Mirrors;
use Drupflare\Anachron\Drupal\Database\RawSelectStatement;
use Drupflare\Anachron\Drupal\Extension\SystemTable;
use Drupflare\Anachron\Drupal\Extension\SystemTableQuery;

final class DB
{
	public static function get(array &$options = [])
	{
		$target = $options['target'] ?? 'default';
		$key = $options['key'] ?? null;
		unset($options['target'], $options['key']);
		return CoreDb::getConnection($target, $key);
	}

	/**
	 * Runs a query into a temporary table and returns the table name, as Drupal 7 did.
	 *
	 * A driver without temporary tables gets a normal table with a random name, dropped when the
	 * request ends.
	 *
	 * @param array<string, mixed> $args
	 * @param array<string, mixed> $options
	 */
	public static function temporary(
		Connection $connection,
		string $query,
		array $args,
		array $options,
	): string {
		[$query, $args] = self::expandArrays($query, $args);
		if ($connection instanceof SupportsTemporaryTablesInterface) {
			return $connection->queryTemporary($query, $args, $options);
		}
		$name = 'db_temporary_' . bin2hex(random_bytes(12));
		$connection->query('CREATE TABLE {' . $name . '} AS ' . $query, $args, $options);
		$schema = $connection->schema();
		register_shutdown_function(static fn() => $schema->dropTable($name));
		return $name;
	}

	/**
	 * Returns the connection for a query on a table, preparing the legacy system table first.
	 */
	public static function forTable(string $table, array &$options = []): Connection
	{
		$connection = self::get($options);
		if ($table === SystemTable::TABLE) {
			SystemTable::sync($connection);
		}
		Mirrors::table($connection, $table);
		return $connection;
	}

	/**
	 * Wraps a write builder on the legacy system table so weights reach the extension config.
	 */
	public static function writing(string $table, object $query, Connection $connection): object
	{
		$query = $table === SystemTable::TABLE ? new SystemTableQuery($query, $connection) : $query;
		return new TrackedQuery($query, $table, true);
	}

	/**
	 * Wraps a select builder so the tables it reads become cache tags when it runs.
	 */
	public static function reading(string $table, object $select): object
	{
		return new TrackedQuery($select, $table, false);
	}

	/**
	 * Marks an array placeholder with the trailing `[]` that Drupal 11 needs to expand it.
	 *
	 * Drupal 7 expanded any placeholder whose value was an array. Drupal 11 refuses unless both the
	 * placeholder and its argument key end in `[]`.
	 *
	 * @param array<string, mixed> $args
	 *
	 * @return array{0: string, 1: array<string, mixed>}
	 *   The query and the arguments, rewritten.
	 */
	public static function expandArrays(string $query, array $args): array
	{
		foreach ($args as $name => $value) {
			if (!is_array($value) || str_ends_with((string) $name, '[]')) {
				continue;
			}
			$pattern = '/' . preg_quote((string) $name, '/') . '(?![\w\[])/';
			$query = (string) preg_replace($pattern, $name . '[]', $query);
			unset($args[$name]);
			$args[$name . '[]'] = $value;
		}
		return [$query, $args];
	}

	/**
	 * Prepares the legacy system table before a raw query that names it, and applies its writes.
	 *
	 * @param array<string, mixed> $options
	 */
	/**
	 * Runs a query and returns its statement, with row counts allowed on a write as Drupal 7 did.
	 *
	 * @param array<string, mixed> $args
	 * @param array<string, mixed> $options
	 */
	public static function execute(
		Connection $connection,
		string $query,
		array $args,
		array $options,
	): mixed {
		if (!QueryTables::isWrite($query)) {
			return self::selected($connection, $connection->query($query, $args, $options));
		}
		$options += [
			'fetch' => FetchAs::Object,
			'allow_delimiter_in_query' => false,
			'allow_square_brackets' => false,
			'pdo' => [],
		];
		$statement = $connection->prepareStatement($query, $options, true);
		try {
			$result = $statement->execute($args, $options);
		} catch (\Exception $e) {
			$connection
				->exceptionHandler()
				->handleExecutionException($e, $statement, $args, $options);
			$result = false;
		}
		return $result ? $statement : null;
	}

	/**
	 * Wraps a select's statement so rowCount() returns its rows, as Drupal 7 did.
	 */
	public static function selected(Connection $connection, ?StatementInterface $statement): mixed
	{
		return $statement ? new RawSelectStatement($statement, $connection) : $statement;
	}

	public static function raw(string $query, array $options, callable $run): mixed
	{
		$connection = self::get($options);
		$system = str_contains($query, '{' . SystemTable::TABLE . '}');
		if ($system) {
			SystemTable::sync($connection);
		}
		Mirrors::query($connection, $query);
		$result = $run($connection, $options);
		if (QueryTables::isWrite($query)) {
			$tables = QueryTables::tables($query);
			if ($tables === null) {
				LegacyCacheCollector::current()?->invalidate([LegacyCacheCollector::BROAD]);
			} else {
				LegacyTables::write($tables);
			}
			if ($system) {
				SystemTable::flush($connection);
			}
			Mirrors::writtenQuery($connection, $query);
		} else {
			LegacyTables::readQuery($query);
		}
		return $result;
	}
}

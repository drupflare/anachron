<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal\Core\Database\Connection;

/**
 * Brings the Drupal 7 tables that anachron keeps in step with Drupal 11 up to date before a query.
 *
 * A class listed in CLASSES answers three static calls: handles() for a table name, mentions() for
 * a query string that names one of its tables in braces, and sync() to create the tables and
 * refresh their rows. A class that does not exist yet is skipped.
 */
final class Mirrors
{
	private const CLASSES = [
		MirroredTables::class,
		VariableTable::class,
		BlockTables::class,
		LanguagesTable::class,
		VocabularyTable::class,
		FilterFormatTable::class,
		NodeTypeTable::class,
		ActionsTable::class,
	];

	/**
	 * Syncs the classes that own a table a builder is made for.
	 */
	public static function table(Connection $db, string $table): void
	{
		foreach (self::classes() as $class) {
			if ($class::handles($table)) {
				$class::sync($db);
			}
		}
	}

	/**
	 * Syncs the classes whose tables a raw query names.
	 */
	public static function query(Connection $db, string $query): void
	{
		foreach (self::classes() as $class) {
			if ($class::mentions($query)) {
				$class::sync($db);
			}
		}
	}

	/**
	 * Applies what legacy code wrote to a table, for the classes that keep one of their own.
	 *
	 * A class with a flush() method answers it after a write builder on its table has run.
	 */
	public static function written(Connection $db, string $table): void
	{
		foreach (self::classes() as $class) {
			if ($class::handles($table) && method_exists($class, 'flush')) {
				$class::flush($db);
			}
		}
	}

	/**
	 * Applies what a raw write query changed, the same way.
	 */
	public static function writtenQuery(Connection $db, string $query): void
	{
		foreach (self::classes() as $class) {
			if ($class::mentions($query) && method_exists($class, 'flush')) {
				$class::flush($db);
			}
		}
	}

	/**
	 * Lists the classes that exist.
	 *
	 * @return list<class-string>
	 *   The mirror classes.
	 */
	private static function classes(): array
	{
		return array_values(array_filter(self::CLASSES, 'class_exists'));
	}
}

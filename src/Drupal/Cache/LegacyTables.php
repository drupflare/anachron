<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Cache;

use Drupflare\Anachron\Drupal\Database\LegacyEntityTables;
use Drupflare\Anachron\Drupal\Database\MirroredTables;
use Drupflare\Anachron\Drupal\Database\PersistedSchema;
use Drupflare\Anachron\Drupal\Path\UrlAlias;
use Drupflare\Anachron\Php\PhaseTrace;

/**
 * Turns the tables a legacy query touches into cache tags.
 *
 * A table that legacy code owns is tagged by name, and every shim write to it invalidates the tag.
 * A table of a Drupal 11 entity type is also tagged with the type's list tag, which core
 * invalidates on every save. Any other table core owns has writers the shims never see, so a read
 * of it makes the page uncacheable.
 */
final class LegacyTables
{
	/**
	 * The value kept for this request.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $entityTables = null;

	/**
	 * The value kept for this request.
	 *
	 * @var array<string, true>|null
	 */
	private static ?array $coreTables = null;

	/**
	 * Drops the memoized table lists.
	 */
	public static function forget(): void
	{
		self::$entityTables = null;
		self::$coreTables = null;
	}

	/**
	 * Adds the tags of something legacy code read.
	 *
	 * @param list<string> $tables
	 *   The table names.
	 */
	public static function read(array $tables): void
	{
		$collector = LegacyCacheCollector::current();
		if ($collector === null) {
			return;
		}
		foreach ($tables as $table) {
			$collector->read([LegacyCacheCollector::tag('legacy:table:', $table)]);
			$entity = self::entityTables()[$table] ?? self::viewOf($table);
			if ($entity !== null) {
				$collector->read(["{$entity}_list"]);
			} elseif (isset(self::coreTables()[$table])) {
				$collector->noCache(
					"a read of the core table $table, which core writes without tags",
				);
			}
		}
	}

	/**
	 * Invalidates the tags of tables a legacy write touched.
	 *
	 * @param list<string> $tables
	 *   The table names.
	 */
	public static function write(array $tables): void
	{
		$collector = LegacyCacheCollector::current();
		if ($collector === null) {
			return;
		}
		$tags = [];
		foreach ($tables as $table) {
			$tags[] = LegacyCacheCollector::tag('legacy:table:', $table);
			$entity = self::entityTables()[$table] ?? self::viewOf($table);
			if ($entity !== null) {
				$tags[] = "{$entity}_list";
			}
		}
		$collector->invalidate($tags);
	}

	/**
	 * Reads a query string, or tags the broad tag when its tables cannot be named.
	 */
	public static function readQuery(string $sql): void
	{
		$tables = QueryTables::tables($sql);
		if ($tables === null) {
			LegacyCacheCollector::current()?->broad('a query names a table outside braces');
			return;
		}
		self::read($tables);
	}

	/**
	 * Names the entity type behind a table that is a view of an entity table.
	 */
	private static function viewOf(string $table): ?string
	{
		return match ($table) {
			UrlAlias::TABLE => 'path_alias',
			MirroredTables::FIELD_CONFIG => 'field_storage_config',
			MirroredTables::FIELD_INSTANCE => 'field_config',
			default => LegacyEntityTables::entityType($table),
		};
	}

	/**
	 * Maps entity table names to their entity type.
	 *
	 * @return array<string, string>
	 *   Entity type ids keyed by table name.
	 */
	private static function entityTables(): array
	{
		if (self::$entityTables === null) {
			self::$entityTables = [];
			foreach (\Drupal::entityTypeManager()->getDefinitions() as $id => $type) {
				foreach (
					[
						$type->getBaseTable(),
						$type->getDataTable(),
						$type->getRevisionTable(),
						$type->getRevisionDataTable(),
					]
					as $table
				) {
					if (is_string($table) && $table !== '') {
						self::$entityTables[$table] = $id;
					}
				}
			}
		}
		return self::$entityTables;
	}

	/**
	 * Lists the tables core modules declare.
	 *
	 * @return array<string, true>
	 *   Table names as keys.
	 */
	private static function coreTables(): array
	{
		if (self::$coreTables === null) {
			self::$coreTables = [];
			$handler = \Drupal::moduleHandler();
			$core = array_filter(
				$handler->getModuleList(),
				static fn($extension) => str_starts_with($extension->getPath(), 'core/'),
			);
			$root = \Drupal::root();
			$signature = is_string($root) ? PersistedSchema::signature($core, $root) : null;
			$stored =
				$signature === null
					? null
					: PersistedSchema::load($signature, PersistedSchema::CORE_TABLES_KEY);
			if ($stored === null) {
				$stored = PhaseTrace::around(
					'core tables compute',
					static function () use ($core, $handler) {
						$tables = [];
						foreach (array_keys($core) as $name) {
							$handler->loadInclude($name, 'install');
							foreach (
								array_keys($handler->invoke($name, 'schema') ?? [])
								as $table
							) {
								$tables[(string) $table] = true;
							}
						}
						return $tables;
					},
					true,
				);
				if ($signature !== null) {
					PersistedSchema::save($signature, $stored, PersistedSchema::CORE_TABLES_KEY);
				}
			}
			self::$coreTables = $stored;
		}
		return self::$coreTables;
	}
}

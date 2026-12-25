<?php

declare(strict_types=1);

use Drupflare\Anachron\Drupal\Cache\LegacyCondition;
use Drupflare\Anachron\Drupal\DB;
use Drupflare\Anachron\Drupal\Database\AffectedRows;
use Drupflare\Anachron\Drupal\Database\EntityTable\EntityTableWrite;
use Drupflare\Anachron\Drupal\Database\IndexSpec;
use Drupflare\Anachron\Drupal\Database\LegacyEntityTables;
use Drupflare\Anachron\Drupal\Path\UrlAlias;
use Drupflare\Anachron\Drupal\Path\UrlAliasDelete;
use Drupflare\Anachron\Drupal\Role\RoleTables;
use Drupflare\Anachron\Drupal\Role\RoleTableSelect;
use Drupflare\Anachron\Drupal\Role\RoleTableSql;
use Drupflare\Anachron\Drupal\Role\RoleTableWrite;

/**
 * @file
 * Compatibility layer for database.inc
 *
 * @link https://www.drupal.org/node/2993033
 *
 * @todo add back `target` support in `$options`
 */

function db_query(string $query, array $args = [], array $options = [])
{
	[$query, $args] = DB::expandArrays(UrlAlias::rewrite($query), $args);
	if (LegacyEntityTables::writesTo($query)) {
		return new AffectedRows(EntityTableWrite::raw($query, $args));
	}
	$query = LegacyEntityTables::rewrite($query);
	if (RoleTableSql::mentions($query)) {
		$result = RoleTableSql::run($query, $args);
		return is_int($result) ? new AffectedRows($result) : $result;
	}
	return DB::raw(
		$query,
		$options,
		static fn($connection, $options) => DB::execute($connection, $query, $args, $options),
	);
}

function db_query_range(
	string $query,
	string|int $from,
	string|int $count,
	array $args = [],
	array $options = [],
) {
	[$query, $args] = DB::expandArrays(UrlAlias::rewrite($query), $args);
	$query = LegacyEntityTables::rewrite($query);
	if (RoleTableSql::mentions($query)) {
		$result = RoleTableSql::run($query, $args, [(int) $from, (int) $count]);
		return is_int($result) ? new AffectedRows($result) : $result;
	}
	return DB::raw(
		$query,
		$options,
		static fn($connection, $options) => DB::selected(
			$connection,
			$connection->queryRange($query, (int) $from, (int) $count, $args, $options),
		),
	);
}

function db_query_temporary($query, array $args = [], array $options = [])
{
	$connection = DB::get($options);
	return DB::temporary($connection, $query, $args, $options);
}

function db_insert(string $table, array $options = [])
{
	if (RoleTables::handles($table)) {
		return new RoleTableWrite($table, 'insert');
	}
	if (LegacyEntityTables::handles($table)) {
		return new EntityTableWrite($table, 'insert');
	}
	$connection = DB::forTable($table, $options);
	return DB::writing($table, $connection->insert($table, $options), $connection);
}

function db_merge(string $table, array $options = [])
{
	if (RoleTables::handles($table)) {
		return new RoleTableWrite($table, 'merge');
	}
	if (LegacyEntityTables::handles($table)) {
		return new EntityTableWrite($table, 'merge');
	}
	$connection = DB::forTable($table, $options);
	return DB::writing($table, $connection->merge($table, $options), $connection);
}

function db_update(string $table, array $options = [])
{
	if (RoleTables::handles($table)) {
		return new RoleTableWrite($table, 'update');
	}
	if (LegacyEntityTables::handles($table)) {
		return new EntityTableWrite($table, 'update');
	}
	$connection = DB::forTable($table, $options);
	return DB::writing($table, $connection->update($table, $options), $connection);
}

function db_delete(string $table, array $options = [])
{
	if (RoleTables::handles($table)) {
		return new RoleTableWrite($table, 'delete');
	}
	if (LegacyEntityTables::handles($table)) {
		return new EntityTableWrite($table, 'delete');
	}
	if ($table === UrlAlias::TABLE) {
		return new UrlAliasDelete(DB::get($options));
	}
	$connection = DB::forTable($table, $options);
	return DB::writing($table, $connection->delete($table, $options), $connection);
}

function db_truncate(string $table, array $options = [])
{
	if (RoleTables::handles($table)) {
		return new RoleTableWrite($table, 'truncate');
	}
	if (LegacyEntityTables::handles($table)) {
		return new EntityTableWrite($table, 'truncate');
	}
	$connection = DB::forTable($table, $options);
	return DB::writing($table, $connection->truncate($table, $options), $connection);
}

function db_select(string $table, ?string $alias = null, array $options = [])
{
	if (RoleTables::handles($table)) {
		return new RoleTableSelect($table);
	}
	$connection = DB::forTable($table, $options);
	if ($table === UrlAlias::TABLE) {
		return DB::reading(
			$table,
			$connection->select(UrlAlias::select($connection), $alias ?? $table, $options),
		);
	}
	if (LegacyEntityTables::handles($table)) {
		return DB::reading(
			$table,
			$connection->select(
				LegacyEntityTables::select($connection, $table),
				$alias ?? $table,
				$options,
			),
		);
	}
	return DB::reading($table, $connection->select($table, $alias, $options));
}

function db_transaction(?string $name = null, array $options = [])
{
	return DB::get($options)->startTransaction((string) $name);
}

function db_like(string $arg)
{
	return DB::get()->escapeLike($arg);
}

function db_and()
{
	return db_condition('AND');
}

function db_or()
{
	return db_condition('OR');
}

function db_condition(string $conjunction)
{
	return new LegacyCondition($conjunction);
}

function db_table_exists(string $table): bool
{
	return DB::get()->schema()->tableExists($table);
}

/**
 * @param mixed[] $spec
 * @param mixed[] $keys_new
 */
function db_add_field(string $table, string $field, array $spec, array $keys_new = []): void
{
	DB::get()->schema()->addField($table, $field, $spec, $keys_new);
}

/**
 * @param mixed[] $spec
 * @param mixed[] $keys_new
 */
function db_change_field(
	string $table,
	string $field,
	string $field_new,
	array $spec,
	array $keys_new = [],
): void {
	DB::get()->schema()->changeField($table, $field, $field_new, $spec, $keys_new);
}

function db_field_exists(string $table, string $field): bool
{
	return DB::get()->schema()->fieldExists($table, $field);
}

/**
 * @param mixed[] $table
 */
function db_create_table(string $name, array $table): void
{
	DB::get()->schema()->createTable($name, $table);
}

function db_drop_table(string $table): bool
{
	return DB::get()->schema()->dropTable($table);
}

function db_rename_table(string $table, string $new_name): void
{
	DB::get()->schema()->renameTable($table, $new_name);
}

function db_drop_field(string $table, string $field): bool
{
	return DB::get()->schema()->dropField($table, $field);
}

/**
 * @param mixed $default
 */
function db_field_set_default(string $table, string $field, $default): void
{
	DB::get()->schema()->fieldSetDefault($table, $field, $default);
}

function db_field_set_no_default(string $table, string $field): void
{
	DB::get()->schema()->fieldSetNoDefault($table, $field);
}

/**
 * @param string[] $fields
 */
function db_add_primary_key(string $table, array $fields): void
{
	DB::get()->schema()->addPrimaryKey($table, $fields);
}

function db_drop_primary_key(string $table): bool
{
	return DB::get()->schema()->dropPrimaryKey($table);
}

/**
 * @param string[] $fields
 */
function db_add_unique_key(string $table, string $name, array $fields): void
{
	DB::get()->schema()->addUniqueKey($table, $name, $fields);
}

function db_drop_unique_key(string $table, string $name): bool
{
	return DB::get()->schema()->dropUniqueKey($table, $name);
}

/**
 * @param mixed[] $fields
 * @param mixed[] $spec
 */
function db_add_index(string $table, string $name, array $fields, array $spec = []): void
{
	DB::get()
		->schema()
		->addIndex($table, $name, $fields, $spec ?: db_index_spec($table, $fields));
}

/**
 * The `$spec` Drupal 11's `addIndex()` requires, for a Drupal 7 call that gave none.
 *
 * @param mixed[] $fields
 *
 * @return mixed[]
 */
function db_index_spec(string $table, array $fields): array
{
	return IndexSpec::for(DB::get(), $table, $fields);
}

function db_drop_index(string $table, string $name): bool
{
	return DB::get()->schema()->dropIndex($table, $name);
}

function db_index_exists(string $table, string $name): bool
{
	return DB::get()->schema()->indexExists($table, $name);
}

/**
 * @return string[]
 */
function db_find_tables(string $table_expression): array
{
	return DB::get()->schema()->findTables($table_expression);
}

function db_driver(): string
{
	// callers compare against mysql, pgsql or sqlite, not the driver namespace
	return DB::get()->databaseType();
}

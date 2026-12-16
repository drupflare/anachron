<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal;
use Drupal\Core\Database\Connection;
use Drupal\Core\Language\LanguageInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use function _legacy_language_object;

/**
 * The Drupal 7 languages table, kept in step with the configurable language entities.
 *
 * Drupal 11 keeps languages as config entities, so the table does not exist and a legacy query
 * that names it fails with "no such table". The table is created on first use and holds one row
 * per language, built the way language_list() builds its objects. A write by legacy code is lost
 * at the next sync, because the rows are rewritten from the entities whenever they change.
 */
final class LanguagesTable
{
	public const TABLE = 'languages';

	/**
	 * The undetermined and not-applicable codes, which Drupal 7 never stored as languages.
	 */
	private const SPECIAL = [
		LanguageInterface::LANGCODE_NOT_SPECIFIED,
		LanguageInterface::LANGCODE_NOT_APPLICABLE,
	];

	/**
	 * The connection the table was last created on.
	 */
	private static ?int $ready = null;

	/**
	 * What the table was last written from: the connection and the language rows.
	 */
	private static ?string $stamp = null;

	/**
	 * Drops what was remembered about the connection and the languages.
	 */
	public static function forget(): void
	{
		self::$ready = null;
		self::$stamp = null;
	}

	/**
	 * Tells whether a table name is the languages table.
	 */
	public static function handles(string $table): bool
	{
		return $table === self::TABLE;
	}

	/**
	 * Tells whether a query names the languages table in braces.
	 */
	public static function mentions(string $query): bool
	{
		return str_contains($query, '{' . self::TABLE . '}');
	}

	/**
	 * Describes the table as Drupal 7's locale module defined it.
	 *
	 * @return array<string, mixed>
	 *   The schema definition.
	 */
	public static function schema(): array
	{
		return [
			'description' => 'List of all available languages in the system.',
			'fields' => [
				'language' => [
					'type' => 'varchar',
					'length' => 12,
					'not null' => true,
					'default' => '',
				],
				'name' => [
					'type' => 'varchar',
					'length' => 64,
					'not null' => true,
					'default' => '',
				],
				'native' => [
					'type' => 'varchar',
					'length' => 64,
					'not null' => true,
					'default' => '',
				],
				'direction' => ['type' => 'int', 'not null' => true, 'default' => 0],
				'enabled' => ['type' => 'int', 'not null' => true, 'default' => 0],
				'plurals' => ['type' => 'int', 'not null' => true, 'default' => 0],
				'formula' => [
					'type' => 'varchar',
					'length' => 255,
					'not null' => true,
					'default' => '',
				],
				'domain' => [
					'type' => 'varchar',
					'length' => 128,
					'not null' => true,
					'default' => '',
				],
				'prefix' => [
					'type' => 'varchar',
					'length' => 128,
					'not null' => true,
					'default' => '',
				],
				'weight' => ['type' => 'int', 'not null' => true, 'default' => 0],
				'javascript' => [
					'type' => 'varchar',
					'length' => 64,
					'not null' => true,
					'default' => '',
				],
			],
			'primary key' => ['language'],
			'indexes' => ['list' => ['weight', 'name']],
		];
	}

	/**
	 * Creates the table when missing and brings its rows in line with the languages.
	 */
	public static function sync(Connection $db): void
	{
		if (self::$ready !== spl_object_id($db)) {
			if (!$db->schema()->tableExists(self::TABLE)) {
				$db->schema()->createTable(self::TABLE, self::schema());
			}
			self::$ready = spl_object_id($db);
			self::$stamp = null;
		}
		$wanted = Drupal::moduleHandler()->moduleExists('language') ? self::rows() : [];
		$stamp = spl_object_id($db) . md5(serialize($wanted));
		if ($stamp === self::$stamp) {
			return;
		}
		self::mirror($db, $wanted);
		self::$stamp = $stamp;
	}

	/**
	 * Builds one row per language, keyed by language code.
	 *
	 * @return array<string, array<string, mixed>>
	 *   The rows keyed by language code.
	 */
	private static function rows(): array
	{
		$rows = [];
		foreach (ConfigurableLanguage::loadMultiple() as $language) {
			if (in_array($language->id(), self::SPECIAL, true)) {
				continue;
			}
			$row = (array) _legacy_language_object($language);
			$rows[$row['language']] = $row;
		}
		return $rows;
	}

	/**
	 * Writes the difference between the table and the rows it should hold.
	 *
	 * @param Connection $db
	 *   The connection.
	 * @param array<string, array<string, mixed>> $wanted
	 *   The rows keyed by language code.
	 */
	private static function mirror(Connection $db, array $wanted): void
	{
		$existing = [];
		foreach ($db->select(self::TABLE, 't')->fields('t')->execute() as $row) {
			$existing[$row->language] = (array) $row;
		}
		foreach ($wanted as $code => $row) {
			$have = $existing[$code] ?? null;
			unset($existing[$code]);
			if ($have === null) {
				$db->insert(self::TABLE)->fields($row)->execute();
			} elseif (!self::same($have, $row)) {
				$db->update(self::TABLE)->fields($row)->condition('language', $code)->execute();
			}
		}
		if ($existing !== []) {
			$db->delete(self::TABLE)->condition('language', array_keys($existing), 'IN')->execute();
		}
	}

	/**
	 * Tells whether a stored row holds the same values as a wanted one.
	 *
	 * @param array<string, mixed> $have
	 *   The stored row.
	 * @param array<string, mixed> $row
	 *   The wanted row.
	 */
	private static function same(array $have, array $row): bool
	{
		foreach ($row as $column => $value) {
			if ((string) ($have[$column] ?? '') !== (string) $value) {
				return false;
			}
		}
		return true;
	}
}

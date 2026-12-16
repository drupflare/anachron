<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database;

use Drupal;
use Drupal\Core\Database\Connection;
use Drupal\taxonomy\Entity\Vocabulary;
use function anachron_taxonomy_vocabulary_object;

/**
 * The Drupal 7 taxonomy_vocabulary table, kept in step with the taxonomy_vocabulary config entities.
 *
 * Drupal 11 keeps vocabularies as config entities, so the table does not exist and a legacy query
 * that names it fails with "no such table". The table is created on first use and holds one row per
 * vocabulary, built by the same helper the taxonomy shims use, so its vid matches the vid that
 * taxonomy_term_data reports. A write by legacy code is lost at the next sync.
 */
final class VocabularyTable
{
	public const TABLE = 'taxonomy_vocabulary';

	/**
	 * The connection the table was last created on.
	 */
	private static ?int $ready = null;

	/**
	 * What the table was last written from: the connection and the vocabulary rows.
	 */
	private static ?string $stamp = null;

	/**
	 * Drops what was remembered about the connection and the vocabularies.
	 */
	public static function forget(): void
	{
		self::$ready = null;
		self::$stamp = null;
	}

	/**
	 * Tells whether a table name is the vocabulary table.
	 */
	public static function handles(string $table): bool
	{
		return $table === self::TABLE;
	}

	/**
	 * Tells whether a query names the vocabulary table in braces.
	 */
	public static function mentions(string $query): bool
	{
		return str_contains($query, '{' . self::TABLE . '}');
	}

	/**
	 * Describes the table as Drupal 7's taxonomy module defined it.
	 *
	 * @return array<string, mixed>
	 *   The schema definition.
	 */
	public static function schema(): array
	{
		return [
			'description' => 'Stores vocabulary information.',
			'fields' => [
				'vid' => ['type' => 'int', 'not null' => true],
				'name' => [
					'type' => 'varchar',
					'length' => 255,
					'not null' => true,
					'default' => '',
				],
				'machine_name' => [
					'type' => 'varchar',
					'length' => 255,
					'not null' => true,
					'default' => '',
				],
				'description' => ['type' => 'text', 'not null' => false, 'size' => 'big'],
				'hierarchy' => [
					'type' => 'int',
					'size' => 'tiny',
					'not null' => true,
					'default' => 0,
				],
				'module' => [
					'type' => 'varchar',
					'length' => 255,
					'not null' => true,
					'default' => '',
				],
				'weight' => ['type' => 'int', 'not null' => true, 'default' => 0],
			],
			'primary key' => ['vid'],
			'indexes' => ['list' => ['weight', 'name']],
		];
	}

	/**
	 * Creates the table when missing and brings its rows in line with the vocabularies.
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
		$wanted = Drupal::moduleHandler()->moduleExists('taxonomy') ? self::rows() : [];
		$stamp = spl_object_id($db) . md5(serialize($wanted));
		if ($stamp === self::$stamp) {
			return;
		}
		self::mirror($db, $wanted);
		self::$stamp = $stamp;
	}

	/**
	 * Builds one row per vocabulary, keyed by vid.
	 *
	 * @return array<int, array<string, mixed>>
	 *   The rows keyed by vid.
	 */
	private static function rows(): array
	{
		$rows = [];
		foreach (Vocabulary::loadMultiple() as $vocabulary) {
			$row = (array) anachron_taxonomy_vocabulary_object($vocabulary);
			$rows[(int) $row['vid']] = $row;
		}
		return $rows;
	}

	/**
	 * Writes the difference between the table and the rows it should hold.
	 *
	 * @param Connection $db
	 *   The connection.
	 * @param array<int, array<string, mixed>> $wanted
	 *   The rows keyed by vid.
	 */
	private static function mirror(Connection $db, array $wanted): void
	{
		$existing = [];
		foreach ($db->select(self::TABLE, 't')->fields('t')->execute() as $row) {
			$existing[(int) $row->vid] = (array) $row;
		}
		foreach ($wanted as $vid => $row) {
			$have = $existing[$vid] ?? null;
			unset($existing[$vid]);
			if ($have === null) {
				$db->insert(self::TABLE)->fields($row)->execute();
			} elseif (!self::same($have, $row)) {
				$db->update(self::TABLE)->fields($row)->condition('vid', $vid)->execute();
			}
		}
		if ($existing !== []) {
			$db->delete(self::TABLE)->condition('vid', array_keys($existing), 'IN')->execute();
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

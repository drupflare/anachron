<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Database\EntityTable;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupflare\Anachron\Drupal\Database\EntityTableViewInterface;
use LogicException;
use function anachron_taxonomy_vid;

/**
 * The Drupal 7 taxonomy_term_data and taxonomy_term_hierarchy tables, in each term's default language.
 *
 * Drupal 11 keeps a term's name, description and weight in taxonomy_term_field_data and its parents
 * in taxonomy_term__parent. Drupal 11 names the vocabulary by machine name, so the vid column maps
 * each machine name to the integer vid the taxonomy shims hand out. A term with no parent reads 0.
 */
final class TermTables implements EntityTableViewInterface
{
	/**
	 * {@inheritdoc}
	 */
	public static function tables(): array
	{
		return [
			'taxonomy_term_data' => 'taxonomy_term',
			'taxonomy_term_hierarchy' => 'taxonomy_term',
		];
	}

	/**
	 * {@inheritdoc}
	 */
	public static function select(Connection $db, string $table): SelectInterface
	{
		return match ($table) {
			'taxonomy_term_data' => self::data($db),
			'taxonomy_term_hierarchy' => self::hierarchy($db),
			default => throw new LogicException("TermTables does not serve $table."),
		};
	}

	/**
	 * One row per term in its default language, with the vocabulary as its integer vid.
	 *
	 * @param Connection $db
	 *   The connection.
	 *
	 * @return SelectInterface
	 *   The select.
	 */
	private static function data(Connection $db): SelectInterface
	{
		$select = $db->select('taxonomy_term_field_data', 'ttfd');
		$select->addField('ttfd', 'tid');
		$select->addExpression(self::vidCase(), 'vid');
		$select->addField('ttfd', 'name');
		$select->addField('ttfd', 'description__value', 'description');
		$select->addField('ttfd', 'description__format', 'format');
		$select->addField('ttfd', 'weight');
		$select->innerJoin('taxonomy_term_data', 'ttd', 'ttd.tid = ttfd.tid');
		$select->addField('ttd', 'uuid');
		$select->where('ttfd.default_langcode = 1');
		return $select;
	}

	/**
	 * A term with no parent gets one row with parent 0; a term with two parents gets two rows.
	 */
	private static function hierarchy(Connection $db): SelectInterface
	{
		$select = $db->select('taxonomy_term_field_data', 'ttfd');
		$select->addField('ttfd', 'tid');
		$select->addExpression('COALESCE(ttp.parent_target_id, 0)', 'parent');
		$select->leftJoin(
			'taxonomy_term__parent',
			'ttp',
			'ttp.entity_id = ttfd.tid AND ttp.deleted = 0 AND ttp.parent_target_id <> 0',
		);
		$select->where('ttfd.default_langcode = 1');
		return $select;
	}

	/**
	 * Builds a CASE that maps each vocabulary machine name to its vid, with 0 for any other name.
	 *
	 * Machine names are written into the SQL as literals, so they must hold only lowercase letters,
	 * digits and underscores, which Drupal enforces for machine names.
	 */
	private static function vidCase(): string
	{
		$when = [];
		foreach (Vocabulary::loadMultiple() as $vocabulary) {
			$machine = (string) $vocabulary->id();
			if (preg_match('/^[a-z0-9_]+$/', $machine) !== 1) {
				throw new LogicException(
					"Vocabulary machine name $machine is not a plain identifier.",
				);
			}
			$when[] = "WHEN '$machine' THEN " . anachron_taxonomy_vid($vocabulary);
		}
		return $when === [] ? '0' : 'CASE ttfd.vid ' . implode(' ', $when) . ' ELSE 0 END';
	}
}

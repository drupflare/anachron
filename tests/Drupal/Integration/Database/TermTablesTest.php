<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupflare\Anachron\Drupal\Database\VocabularyTable;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class TermTablesTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'taxonomy'];

	private int $vid;

	private int $parentTid;

	private int $childTid;

	protected function setUp(): void
	{
		parent::setUp();
		VocabularyTable::forget();
		$this->installEntitySchema('user');
		$this->installEntitySchema('taxonomy_term');
		Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
		$parent = Term::create(['vid' => 'tags', 'name' => 'Parent', 'weight' => 3]);
		$parent->save();
		$child = Term::create([
			'vid' => 'tags',
			'name' => 'Child',
			'parent' => [['target_id' => $parent->id()]],
		]);
		$child->save();
		$this->parentTid = (int) $parent->id();
		$this->childTid = (int) $child->id();
		$this->vid = (int) taxonomy_vocabulary_machine_name_load('tags')->vid;
	}

	public function testARawQueryReadsTheDrupalSevenTermColumns(): void
	{
		$row = db_query(
			'SELECT tid, vid, name, weight FROM {taxonomy_term_data} WHERE tid = :tid',
			[':tid' => $this->parentTid],
		)->fetchObject();

		self::assertSame('Parent', $row->name);
		self::assertSame($this->vid, (int) $row->vid);
		self::assertSame(3, (int) $row->weight);
	}

	public function testABuilderJoinsTheVocabularyTable(): void
	{
		$query = db_select('taxonomy_term_data', 't');
		$query->join('taxonomy_vocabulary', 'v', 'v.vid = t.vid');
		$query->fields('t', ['name']);
		$query->fields('v', ['machine_name', 'module']);
		$query->condition('t.tid', $this->childTid);

		$row = $query->execute()->fetchObject();

		self::assertSame('Child', $row->name);
		self::assertSame('tags', $row->machine_name);
		self::assertSame('taxonomy', $row->module);
	}

	public function testTheHierarchyHasAParentZeroRowForRootTerms(): void
	{
		$root = db_query('SELECT parent FROM {taxonomy_term_hierarchy} WHERE tid = :tid', [
			':tid' => $this->parentTid,
		])->fetchCol();
		$child = db_query('SELECT parent FROM {taxonomy_term_hierarchy} WHERE tid = :tid', [
			':tid' => $this->childTid,
		])->fetchCol();

		self::assertSame([0], array_map('intval', $root));
		self::assertSame([$this->parentTid], array_map('intval', $child));
	}

	public function testARawQueryReadsTheVocabularyColumns(): void
	{
		$row = db_query(
			'SELECT vid, name, machine_name, hierarchy, module FROM {taxonomy_vocabulary} WHERE machine_name = :name',
			[':name' => 'tags'],
		)->fetchObject();

		self::assertSame($this->vid, (int) $row->vid);
		self::assertSame('Tags', $row->name);
		self::assertSame('taxonomy', $row->module);
		self::assertSame(0, (int) $row->hierarchy);
	}
}

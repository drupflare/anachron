<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Path;

use Drupal\path_alias\Entity\PathAlias;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class UrlAliasTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'path_alias'];

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('path_alias');
		PathAlias::create(['path' => '/node/1', 'alias' => '/about', 'langcode' => 'und'])->save();
		PathAlias::create(['path' => '/node/2', 'alias' => '/team', 'langcode' => 'und'])->save();
	}

	public function testARawQueryReadsAliasesWithoutTheLeadingSlash(): void
	{
		$row = db_query(
			'SELECT pid, source, alias, language FROM {url_alias} WHERE source = :source',
			[
				':source' => 'node/1',
			],
		)->fetchObject();

		self::assertSame('about', $row->alias);
		self::assertSame('und', $row->language);
		self::assertNotEmpty($row->pid);
	}

	public function testALikeQueryMatchesTheWildcardSource(): void
	{
		$pids = db_query('SELECT pid FROM {url_alias} WHERE source = :s OR source LIKE :w', [
			':s' => 'node',
			':w' => 'node/%',
		])->fetchCol();

		self::assertCount(2, $pids);
	}

	public function testABuilderCountsAndJoinsTheTable(): void
	{
		self::assertSame(2, (int) db_select('url_alias')->countQuery()->execute()->fetchField());

		$query = db_select('path_alias', 'pa');
		$query->leftJoin('url_alias', 'ua', 'pa.id = ua.pid');
		$query->fields('ua', ['alias']);
		$query->condition('pa.path', '/node/2');

		self::assertSame('team', $query->execute()->fetchField());
	}

	public function testADeleteGoesThroughTheEntityStorage(): void
	{
		$deleted = db_delete('url_alias')->condition('source', 'node/1')->execute();

		self::assertSame(1, $deleted);
		self::assertCount(1, PathAlias::loadMultiple());
		self::assertSame(
			0,
			(int) db_query('SELECT COUNT(*) FROM {url_alias} WHERE alias = :a', [
				':a' => 'about',
			])->fetchField(),
		);
	}

	public function testADeleteThatMatchesNothingDeletesNothing(): void
	{
		self::assertSame(0, db_delete('url_alias')->condition('source', 'node/99')->execute());
		self::assertCount(2, PathAlias::loadMultiple());
	}
}

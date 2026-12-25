<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

use Drupal\filter\Entity\FilterFormat;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class FilterFormatTableTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system', 'user', 'filter'];

	public function testABuilderAndARawQueryReadTheTextFormats(): void
	{
		FilterFormat::create(['format' => 'full', 'name' => 'Full HTML', 'weight' => 2])->save();

		$builder = db_select('filter_format', 'f')->fields('f', ['name', 'weight']);
		$row = $builder->condition('f.format', 'full')->execute()->fetchObject();

		self::assertSame('Full HTML', $row->name);
		self::assertSame(2, (int) $row->weight);

		FilterFormat::load('full')->delete();

		self::assertSame(
			[],
			db_query('SELECT format FROM {filter_format} WHERE format = :f', [
				':f' => 'full',
			])->fetchCol(),
		);
	}
}

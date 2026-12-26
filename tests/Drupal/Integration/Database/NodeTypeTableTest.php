<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

use Drupal\node\Entity\NodeType;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class NodeTypeTableTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node'];

	public function testABuilderAndARawQueryReadTheContentTypes(): void
	{
		NodeType::create(['type' => 'page', 'name' => 'Basic page'])->save();

		$name = db_select('node_type', 't')
			->fields('t', ['name'])
			->condition('t.type', 'page')
			->execute()
			->fetchField();
		db_delete('node_type')->condition('type', 'gone')->execute();

		self::assertSame('Basic page', $name);
		self::assertSame(['page'], db_query('SELECT type FROM {node_type}')->fetchCol());
	}
}

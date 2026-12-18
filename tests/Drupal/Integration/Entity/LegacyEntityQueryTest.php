<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Entity;

use Drupal\node\Entity\NodeType;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class LegacyEntityQueryTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node'];

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installEntitySchema('node');
		$this->installConfig(['node']);
		NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
	}

	public function testAContentEntityQueryThatNeverStatesAccessCheckRuns(): void
	{
		$ids = \Drupal::entityQuery('node')->condition('type', 'page')->execute();

		self::assertSame([], $ids);
	}

	public function testAConfigEntityQueryStillRuns(): void
	{
		$ids = \Drupal::entityQuery('node_type')->execute();

		self::assertSame(['page' => 'page'], $ids);
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Database;

use Drupflare\Anachron\Drupal\Database\IndexSpec;
use PHPUnit\Framework\TestCase;

final class IndexSpecTest extends TestCase
{
	public function testMysqlColumnTypesBecomeFieldSpecifications(): void
	{
		self::assertSame(
			[
				'name' => ['type' => 'varchar', 'mysql_type' => 'VARCHAR', 'length' => 255],
				'id' => ['type' => 'int', 'mysql_type' => 'INT', 'length' => 10],
				'body' => ['type' => 'longtext', 'mysql_type' => 'LONGTEXT'],
			],
			IndexSpec::fields([
				'name' => 'varchar(255)',
				'id' => 'int(10) unsigned',
				'body' => 'longtext',
			]),
		);
	}
}

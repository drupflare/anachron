<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions;

use Drupal\Component\Render\MarkupInterface;
use PHPUnit\Framework\TestCase;

final class ThemeTableCellsTest extends TestCase
{
	public function testDrupalSevenStringCellsStayMarkupInEveryRowShape(): void
	{
		$table = anachron_d7_table_cells([
			'header' => ['<b>Name</b>', ['data' => 'Ops']],
			'rows' => [['<a>x</a>', 3], ['data' => [['data' => '<i>y</i>']], 'class' => ['odd']]],
		]);

		self::assertInstanceOf(MarkupInterface::class, $table['header'][0]);
		self::assertInstanceOf(MarkupInterface::class, $table['header'][1]['data']);
		self::assertSame('<a>x</a>', (string) $table['rows'][0][0]);
		self::assertSame(3, $table['rows'][0][1]);
		self::assertInstanceOf(MarkupInterface::class, $table['rows'][1]['data'][0]['data']);
		self::assertSame(['odd'], $table['rows'][1]['class']);
	}
}

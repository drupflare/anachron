<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use PHPUnit\Framework\TestCase;

final class UtilityTest extends TestCase
{
	public function testVarExportQuotesStringsAndKeysAssociativeArrays(): void
	{
		self::assertSame(
			"array(\n  'a' => TRUE,\n  'b' => \"it's\",\n)",
			drupal_var_export(['a' => true, 'b' => "it's"]),
		);
	}
}

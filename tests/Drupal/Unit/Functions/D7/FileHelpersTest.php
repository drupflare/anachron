<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../../src/Drupal/functions/d7/includes/common.php';

final class FileHelpersTest extends TestCase
{
	public function testAStylesheetIsReadAsWritten(): void
	{
		$file = tempnam(sys_get_temp_dir(), 'anachron-css-');
		file_put_contents($file, "@import 'x.css';\n.a { color: red }\n");

		self::assertSame("@import 'x.css';\n.a { color: red }\n", drupal_load_stylesheet($file));
		unlink($file);
	}
}

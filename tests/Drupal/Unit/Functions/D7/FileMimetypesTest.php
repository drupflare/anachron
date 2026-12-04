<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupflare\Anachron\Drupal\File\D7MimeData;
use PHPUnit\Framework\TestCase;

final class FileMimetypesTest extends TestCase
{
	public function testGeneratedMimeDataIsConsistent(): void
	{
		$mapping = D7MimeData::mapping();

		$this->assertSame(256, $mapping['extensions']['jpg']);
		$this->assertSame('image/jpeg', $mapping['mimetypes'][256]);
		foreach ($mapping['extensions'] as $extension => $id) {
			$this->assertArrayHasKey($id, $mapping['mimetypes'], (string) $extension);
		}
		foreach (D7MimeData::iconMap() as $mime => $icon) {
			$this->assertNotSame('', $icon, $mime);
		}
	}
}

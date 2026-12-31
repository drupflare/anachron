<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupal\Core\Extension\Extension;
use Drupflare\Anachron\Drupal\Extension\DrupalSevenExtension;
use Drupflare\Anachron\Drupal\Extension\LegacyExtension;
use PHPUnit\Framework\TestCase;

final class DrupalSevenExtensionTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/anachron-d7-' . bin2hex(random_bytes(6));
		foreach (['modern' => 'modern.info.yml', 'seven' => 'seven.info'] as $name => $info) {
			mkdir("$this->root/$name/includes", 0777, true);
			file_put_contents("$this->root/$name/$info", '');
		}
	}

	protected function tearDown(): void
	{
		foreach (glob("$this->root/*/includes/*.inc") as $file) {
			unlink($file);
		}
		foreach (glob("$this->root/*/*.info*") as $file) {
			unlink($file);
		}
		array_map('rmdir', glob("$this->root/*/includes"));
		array_map('rmdir', glob("$this->root/*"));
		rmdir($this->root);
	}

	public function testTheNearestInfoFileDecides(): void
	{
		self::assertFalse(DrupalSevenExtension::owns("$this->root/modern/includes/a.inc"));
		self::assertTrue(DrupalSevenExtension::owns("$this->root/seven/includes/a.inc"));
		self::assertFalse(DrupalSevenExtension::owns("$this->root/a.inc"));
	}

	public function testOneFileObjectReadsAsBothDrupalSevenAndAnExtension(): void
	{
		$extension = new Extension(
			$this->root,
			'module',
			'modern/modern.info.yml',
			'modern.module',
		);
		$file = LegacyExtension::of($extension, ['name' => 'Modern']);

		self::assertInstanceOf(Extension::class, $file);
		self::assertSame('modern', $file->getName());
		self::assertSame('modern', $file->name);
		self::assertSame('module', $file->type);
		self::assertSame('modern/modern.module', $file->uri);
		self::assertSame('modern/modern.module', $file->filename);
		self::assertSame('modern.module', $file->getExtensionFilename());
		self::assertSame('Modern', $file->info['name']);
		self::assertFalse(isset($file->status));
	}
}

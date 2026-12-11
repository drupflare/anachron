<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Database;

use Drupal\Core\Extension\Extension;
use Drupflare\Anachron\Drupal\Database\PersistedSchema;
use PHPUnit\Framework\TestCase;

final class PersistedSchemaTest extends TestCase
{
	private string $root = '';

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/anachron-schema-' . bin2hex(random_bytes(4));
		mkdir($this->root . '/mod_a', 0777, true);
		mkdir($this->root . '/mod_b', 0777, true);
		foreach (['mod_a', 'mod_b'] as $name) {
			file_put_contents($this->root . "/$name/$name.info.yml", "name: $name\ntype: module\n");
		}
		file_put_contents($this->root . '/mod_a/mod_a.install', "<?php\n");
	}

	protected function tearDown(): void
	{
		foreach (['mod_a', 'mod_b'] as $name) {
			foreach (glob($this->root . "/$name/*") ?: [] as $file) {
				unlink($file);
			}
			rmdir($this->root . "/$name");
		}
		rmdir($this->root);
	}

	/**
	 * @return array<string, Extension>
	 */
	private function modules(string ...$names): array
	{
		$modules = [];
		foreach ($names as $name) {
			$modules[$name] = new Extension($this->root, 'module', "$name/$name.info.yml");
		}
		return $modules;
	}

	private function signature(array $modules): ?string
	{
		return PersistedSchema::signature($modules, $this->root);
	}

	public function testTheSameInputsGiveTheSameSignature(): void
	{
		$modules = $this->modules('mod_a', 'mod_b');

		self::assertNotNull($this->signature($modules));
		self::assertSame($this->signature($modules), $this->signature($modules));
	}

	public function testAddingAModuleChangesTheSignature(): void
	{
		self::assertNotSame(
			$this->signature($this->modules('mod_a')),
			$this->signature($this->modules('mod_a', 'mod_b')),
		);
	}

	public function testTheLoadOrderOfModulesChangesTheSignature(): void
	{
		self::assertNotSame(
			$this->signature($this->modules('mod_a', 'mod_b')),
			$this->signature($this->modules('mod_b', 'mod_a')),
		);
	}

	public function testAChangedInstallFileSizeChangesTheSignature(): void
	{
		$modules = $this->modules('mod_a', 'mod_b');
		$before = $this->signature($modules);

		file_put_contents($this->root . '/mod_a/mod_a.install', "<?php\n// longer\n");
		clearstatcache();

		self::assertNotSame($before, $this->signature($modules));
	}

	public function testATouchedInstallFileOfTheSameSizeKeepsTheSignature(): void
	{
		$modules = $this->modules('mod_a', 'mod_b');
		$before = $this->signature($modules);
		$install = $this->root . '/mod_a/mod_a.install';

		touch($install, filemtime($install) + 100);
		clearstatcache();

		self::assertSame($before, $this->signature($modules));
	}

	public function testAModuleWithoutAnInstallFileIsStillPartOfTheSignature(): void
	{
		$without = $this->signature($this->modules('mod_b'));

		self::assertNotSame($without, $this->signature($this->modules('mod_a')));
		self::assertSame($without, $this->signature($this->modules('mod_b')));
	}
}

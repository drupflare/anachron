<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Loads what Composer would in a fresh process, once per kind of host.
 */
final class ComposerFilesTest extends TestCase
{
	private const ROOT = __DIR__ . '/../..';

	public function testComposerLoadsOnlyThePolyfillsAndTheCmsSwitch(): void
	{
		$composer = json_decode((string) file_get_contents(self::ROOT . '/composer.json'), true);

		self::assertSame(
			['src/Php/polyfills.php', 'src/composer.php'],
			$composer['autoload']['files'],
		);
	}

	public function testAHostWithNoCmsGetsNoCmsFiles(): void
	{
		self::assertSame([], $this->loaded(''));
	}

	public function testAJoomlaHostGetsOnlyTheJoomlaLayer(): void
	{
		$loaded = $this->loaded(
			'define("_JEXEC", 1); class JLoader {' .
				' public static function registerAlias() {}' .
				' public static function registerNamespace() {} }',
		);

		self::assertContains('Joomla/bootstrap.php', $loaded);
		self::assertSame([], preg_grep('#^Drupal/#', $loaded));
	}

	public function testADrupalHostGetsTheDrupalLayer(): void
	{
		$loaded = $this->loaded('require "vendor/autoload.php";');

		self::assertContains('Drupal/bootstrap.php', $loaded);
		self::assertSame([], preg_grep('#^Joomla/#', $loaded));
	}

	/**
	 * Runs the host's setup, then src/composer.php, and lists the CMS files that were loaded.
	 *
	 * @return array<int, string>
	 *   Paths under src/.
	 */
	private function loaded(string $setup): array
	{
		$script =
			$setup .
			' require "src/composer.php";' .
			' echo "@@", json_encode(array_values(preg_grep("#/src/(Drupal|Joomla)/#",' .
			' get_included_files())));';
		$command =
			'cd ' .
			escapeshellarg(self::ROOT) .
			' && ' .
			escapeshellarg(PHP_BINARY) .
			' -r ' .
			escapeshellarg($script);

		$output = (string) shell_exec($command);
		$files = json_decode((string) substr($output, (int) strrpos($output, '@@') + 2), true);
		self::assertIsArray($files, $output);

		return array_map(
			static fn(string $file): string => substr($file, strpos($file, '/src/') + 5),
			$files,
		);
	}
}

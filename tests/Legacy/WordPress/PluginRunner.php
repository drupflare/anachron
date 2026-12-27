<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Legacy\WordPress;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Rewrites a plugin with bin/rewrite-syntax.php and runs it on the interpreter running the tests.
 *
 * The plugin runs in a child process with the WordPress stand-ins and the polyfills preloaded, so
 * no two plugins share a function table and a redeclared name cannot leak between tests.
 */
final class PluginRunner
{
	private const DIAGNOSTICS = [
		'Deprecated:',
		'Warning:',
		'Notice:',
		'Fatal error:',
		'Parse error:',
	];

	public static function root(): string
	{
		return dirname(__DIR__, 3);
	}

	/**
	 * Copies a plugin through the rewriter and returns the path of the copy.
	 *
	 * @return array{report: array<string, mixed>, path: string}
	 *   The rewriter's JSON report and the path the rewritten plugin was written to.
	 */
	public static function rewrite(string $source): array
	{
		$target = sys_get_temp_dir() . '/anachron-wp-' . bin2hex(random_bytes(6));
		$command =
			escapeshellarg(PHP_BINARY) .
			' ' .
			escapeshellarg(self::root() . '/bin/rewrite-syntax.php') .
			' ' .
			escapeshellarg($source) .
			' ' .
			escapeshellarg($target) .
			' --php-only 2>&1';
		exec($command, $lines, $code);
		$report = json_decode(implode("\n", $lines), true);
		if ($code !== 0 || !is_array($report)) {
			throw new RuntimeException('rewrite-syntax failed: ' . implode("\n", $lines));
		}
		return ['report' => $report, 'path' => $target];
	}

	/**
	 * Runs a plugin's main file through the driver and returns what it printed.
	 *
	 * @return array{output: string, code: int}
	 *   Standard output and error together, and the exit status.
	 */
	public static function run(string $mainFile): array
	{
		$command =
			escapeshellarg(PHP_BINARY) .
			' -d display_errors=1 -d error_reporting=-1 -d log_errors=0' .
			' -d auto_prepend_file=' .
			escapeshellarg(self::root() . '/tests/fixtures/wordpress/stubs/wp-stubs.php') .
			' ' .
			escapeshellarg(self::root() . '/tests/fixtures/wordpress/stubs/drive.php') .
			' ' .
			escapeshellarg($mainFile) .
			' 2>&1';
		exec($command, $lines, $code);
		return ['output' => $lines === [] ? '' : implode("\n", $lines) . "\n", 'code' => $code];
	}

	/**
	 * Lists the PHP messages a run printed; an empty list means the run was clean.
	 *
	 * @return list<string>
	 */
	public static function diagnostics(string $output): array
	{
		$found = [];
		foreach (explode("\n", $output) as $line) {
			foreach (self::DIAGNOSTICS as $marker) {
				if (str_contains($line, $marker)) {
					$found[] = $line;
				}
			}
		}
		return $found;
	}

	public static function remove(string $path): void
	{
		if (is_file($path)) {
			unlink($path);
			return;
		}
		if (!is_dir($path)) {
			return;
		}
		$walk = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($walk as $entry) {
			$entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
		}
		rmdir($path);
	}
}

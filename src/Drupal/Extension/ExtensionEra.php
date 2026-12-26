<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Says which Drupal each file of a tree was written for.
 *
 * Drupal 7 and Drupal 10 extensions can then be rewritten in one run. `ts/extension-era.ts` is the
 * port.
 */
final class ExtensionEra
{
	/**
	 * Whether each extension directory, ending in a slash or empty for the root, is Drupal 7.
	 *
	 * @var array<string, bool>
	 */
	private array $directories = [];

	/**
	 * The extension directories whose `core_version_requirement` admits Drupal 11 or later only.
	 *
	 * @var array<string, true>
	 */
	private array $laterOnly = [];

	/**
	 * Reads the info files of a tree.
	 *
	 * @param string[] $files
	 *   Paths relative to the root of the tree.
	 * @param callable(string): string $read
	 *   Returns the contents of a file, called for each `.info.yml` only.
	 */
	public function __construct(array $files, callable $read)
	{
		foreach (preg_grep('/\.info(\.yml)?$/', $files) ?: [] as $file) {
			$directory = self::directory($file);
			// a .info means drupal 7, also beside the .info.yml generated from it
			$this->directories[$directory] =
				($this->directories[$directory] ?? false) || str_ends_with($file, '.info');
			if (
				str_ends_with($file, '.info.yml') &&
				self::admitsOnlyEleven((string) $read($file))
			) {
				$this->laterOnly[$directory] = true;
			}
		}
	}

	/**
	 * The era of the nearest extension above a file.
	 *
	 * @param string $path
	 *   A path relative to the root of the tree.
	 *
	 * @return bool|null
	 *   TRUE under a Drupal 7 extension, FALSE under a later one, NULL outside every extension.
	 */
	public function of(string $path): ?bool
	{
		$directory = $this->nearest($path);
		return $directory === null ? null : $this->directories[$directory];
	}

	/**
	 * Tells whether a file is left as written.
	 *
	 * It sits under an extension that admits Drupal 11 or later only, and that is not Drupal 7.
	 */
	public function passthrough(string $path): bool
	{
		$directory = $this->nearest($path);
		return $directory !== null &&
			isset($this->laterOnly[$directory]) &&
			!$this->directories[$directory];
	}

	/**
	 * Tells whether a file gets the Drupal 7 rewrites.
	 *
	 * A file outside every extension counts as Drupal 7 only if all of them are.
	 */
	public function drupalSeven(string $path): bool
	{
		return $this->of($path) ??
			$this->directories !== [] && !in_array(false, $this->directories, true);
	}

	/**
	 * The nearest extension directory above a path, or NULL outside every extension.
	 */
	private function nearest(string $path): ?string
	{
		$directory = self::directory($path);
		while (!isset($this->directories[$directory]) && $directory !== '') {
			$directory = self::directory(rtrim($directory, '/'));
		}
		return isset($this->directories[$directory]) ? $directory : null;
	}

	/**
	 * Tells whether a `core_version_requirement` admits Drupal 11 or later and nothing older.
	 *
	 * Only `^N`, `>=N` and exact-major forms joined by `||` count; any other form is not admitted,
	 * so the extension is rewritten as before.
	 */
	private static function admitsOnlyEleven(string $info): bool
	{
		if (preg_match('/^core_version_requirement[ \t]*:[ \t]*([^\n]+)/m', $info, $found) !== 1) {
			return false;
		}
		$value = trim($found[1]);
		if (preg_match('/^([\'"])(.*?)\1/', $value, $quoted) === 1) {
			$value = $quoted[2];
		} else {
			$value = trim((string) preg_replace('/\s+#[^\n]*$/', '', $value));
		}
		foreach (explode('||', $value) as $range) {
			if (
				preg_match('/^\s*(\^|>=)\s*(\d+)(\.(\d+|x))*\s*$/', $range, $version) !== 1 ||
				(int) $version[2] < 11
			) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The directory of a path, with its trailing slash.
	 */
	private static function directory(string $path): string
	{
		$slash = strrpos($path, '/');
		return $slash === false ? '' : substr($path, 0, $slash + 1);
	}
}

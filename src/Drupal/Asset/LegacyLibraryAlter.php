<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Asset;

use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * Runs Drupal 7's `hook_library_alter()` over the Drupal 11 libraries of one module.
 *
 * Drupal 7 keys `js` and `css` by a path from the document root and lists `dependencies` as
 * module and name pairs. Drupal 11 keys them relative to the extension, groups CSS by category and
 * writes dependencies as `extension/library`. The four keys are converted into Drupal 7's shape,
 * the alter runs on that, and only the keys it changed are converted back. Everything else in a
 * Drupal 11 library stays as it was.
 */
final class LegacyLibraryAlter
{
	private const KEYS = ['version', 'js', 'css', 'dependencies'];

	/**
	 * Runs the alter over the libraries and writes back what it changed.
	 *
	 * @param array<string, array<string, mixed>> $libraries
	 *   The Drupal 11 libraries of the module, keyed by library name.
	 * @param string $module
	 *   The module name, passed to the alter as Drupal 7 did.
	 * @param string $path
	 *   The module path from the document root.
	 * @param callable(array<string, array<string, mixed>>): void $alter
	 *   Runs the Drupal 7 alter over the converted libraries.
	 */
	public static function run(
		array &$libraries,
		string $module,
		string $path,
		callable $alter,
	): void {
		$legacy = array_map(
			static fn(array $library): array => self::toDrupalSeven($library, $path),
			$libraries,
		);
		$before = $legacy;
		$alter($legacy);

		$lossy = false;
		foreach ($legacy as $name => $after) {
			$previous = $before[$name] ?? [];
			$libraries[$name] ??= [];
			foreach (self::KEYS as $key) {
				if (($after[$key] ?? null) === ($previous[$key] ?? null)) {
					continue;
				}
				if (!array_key_exists($key, $after)) {
					unset($libraries[$name][$key]);
					continue;
				}
				$converted = self::fromKey($key, $after[$key], $libraries[$name], $path);
				if ($converted === null) {
					$lossy = true;
					continue;
				}
				$libraries[$name][$key] = $converted;
			}
		}
		if ($lossy) {
			CompatibilityRecord::note(
				'hook_library_alter',
				CompatibilityRecord::CHANGED,
				"a library of $module changed in a shape Drupal 11 cannot hold; its Drupal 11 value was kept",
			);
		}
	}

	/**
	 * Gives one Drupal 11 library the keys Drupal 7 reads.
	 *
	 * @param array<string, mixed> $library
	 *   The Drupal 11 library.
	 * @param string $path
	 *   The module path from the document root.
	 *
	 * @return array<string, mixed>
	 *   The Drupal 7 shape of the four keys.
	 */
	public static function toDrupalSeven(array $library, string $path): array
	{
		$legacy = [];
		if (array_key_exists('version', $library)) {
			$legacy['version'] = $library['version'];
		}
		if (is_array($library['js'] ?? null)) {
			$legacy['js'] = self::legacyFiles($library['js'], $path);
		}
		if (is_array($library['css'] ?? null)) {
			$legacy['css'] = [];
			foreach ($library['css'] as $files) {
				if (is_array($files)) {
					$legacy['css'] += self::legacyFiles($files, $path);
				}
			}
		}
		if (is_array($library['dependencies'] ?? null)) {
			$legacy['dependencies'] = array_map(
				self::legacyDependency(...),
				$library['dependencies'],
			);
		}
		return $legacy;
	}

	/**
	 * Converts one changed key back to Drupal 11, or returns null when it has no Drupal 11 form.
	 *
	 * @param array<string, mixed> $library
	 *   The Drupal 11 library before the alter, for the CSS categories it already had.
	 */
	private static function fromKey(string $key, mixed $value, array $library, string $path): mixed
	{
		return match ($key) {
			'version' => is_scalar($value) ? (string) $value : null,
			'js' => is_array($value) ? self::nativeFiles($value, $path) : null,
			'css' => is_array($value)
				? self::nativeCss($value, $library['css'] ?? [], $path)
				: null,
			'dependencies' => is_array($value) ? self::nativeDependencies($value) : null,
			default => null,
		};
	}

	/**
	 * @param array<string, mixed> $files
	 *
	 * @return array<string, mixed>
	 */
	private static function legacyFiles(array $files, string $path): array
	{
		$legacy = [];
		foreach ($files as $file => $options) {
			$legacy[self::legacyPath((string) $file, $path)] = $options;
		}
		return $legacy;
	}

	/**
	 * @param array<string, mixed> $files
	 *
	 * @return array<string, mixed>
	 */
	private static function nativeFiles(array $files, string $path): array
	{
		$native = [];
		foreach ($files as $file => $options) {
			$native[self::nativePath((string) $file, $path)] = $options;
		}
		return $native;
	}

	/**
	 * Puts CSS back in its category, and a file the alter added in the theme category.
	 *
	 * @param array<string, mixed> $files
	 * @param array<string, mixed> $categories
	 *   The Drupal 11 CSS grouped by category before the alter.
	 */
	private static function nativeCss(array $files, array $categories, string $path): array
	{
		$categoryOf = [];
		foreach ($categories as $category => $entries) {
			if (!is_array($entries)) {
				continue;
			}
			foreach (array_keys($entries) as $file) {
				$categoryOf[self::legacyPath((string) $file, $path)] = (string) $category;
			}
		}
		$native = [];
		foreach ($files as $file => $options) {
			$file = (string) $file;
			$category = $categoryOf[$file] ?? 'theme';
			$native[$category][self::nativePath($file, $path)] = $options;
		}
		return $native;
	}

	/**
	 * @param array<int, mixed> $dependencies
	 *
	 * @return array<int, string>|null
	 *   The Drupal 11 dependencies, or null when one is not a name or a pair.
	 */
	private static function nativeDependencies(array $dependencies): ?array
	{
		$native = [];
		foreach ($dependencies as $dependency) {
			if (is_string($dependency)) {
				$native[] = $dependency;
				continue;
			}
			if (
				!is_array($dependency) ||
				count($dependency) !== 2 ||
				!is_string($dependency[0] ?? null) ||
				!is_string($dependency[1] ?? null)
			) {
				return null;
			}
			$native[] = $dependency[0] . '/' . $dependency[1];
		}
		return $native;
	}

	private static function legacyDependency(mixed $dependency): mixed
	{
		if (is_string($dependency) && str_contains($dependency, '/')) {
			return explode('/', $dependency, 2);
		}
		return $dependency;
	}

	private static function legacyPath(string $file, string $path): string
	{
		if (self::isUrl($file)) {
			return $file;
		}
		if (str_starts_with($file, '/')) {
			return substr($file, 1);
		}
		return "$path/$file";
	}

	private static function nativePath(string $file, string $path): string
	{
		if (self::isUrl($file)) {
			return $file;
		}
		if (str_starts_with($file, "$path/")) {
			return substr($file, strlen($path) + 1);
		}
		return '/' . $file;
	}

	private static function isUrl(string $file): bool
	{
		return (bool) preg_match('#^(https?:)?//#', $file);
	}
}

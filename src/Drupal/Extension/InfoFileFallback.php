<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Component\Serialization\Yaml;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * Answers a read of a Drupal 7 `.info` file from the `.info.yml` Drupal 11 keeps instead.
 */
final class InfoFileFallback
{
	/**
	 * Reads the info of an extension whose `.info` file does not exist.
	 *
	 * @param string $filename
	 *   The `.info` path Drupal 7 code asked for.
	 *
	 * @return array<string, mixed>|null
	 *   The info as `drupal_parse_info_file()` returned it, or null when no `.info.yml` is found.
	 */
	public static function read(string $filename): ?array
	{
		if (!str_ends_with($filename, '.info')) {
			return null;
		}
		$yaml = self::yamlPath($filename);
		if ($yaml === null) {
			return null;
		}
		$data = Yaml::decode((string) file_get_contents($yaml));
		if (!is_array($data)) {
			return null;
		}
		CompatibilityRecord::note(
			'info file read',
			CompatibilityRecord::CHANGED,
			"$filename answered from " . basename($yaml),
		);
		return self::toDrupalSeven($data);
	}

	/**
	 * Finds the `.info.yml` beside the path, or the install profile of that name.
	 */
	private static function yamlPath(string $filename): ?string
	{
		if (is_file("$filename.yml")) {
			return "$filename.yml";
		}
		if (!str_starts_with(ltrim($filename, './'), 'profiles/') || !\Drupal::hasContainer()) {
			return null;
		}
		$list = \Drupal::service('extension.list.profile');
		$name = basename($filename, '.info');
		if (!$list->exists($name)) {
			return null;
		}
		$path = \Drupal::root() . '/' . $list->getPathname($name);
		return is_file($path) ? $path : null;
	}

	/**
	 * Gives the keys a Drupal 7 reader expects.
	 *
	 * A Drupal 11 profile lists its modules under `install`, and a module's dependencies carry a
	 * project prefix (`drupal:node`). The `type` key has no Drupal 7 counterpart.
	 *
	 * @param array<string, mixed> $data
	 *   The decoded `.info.yml`.
	 *
	 * @return array<string, mixed>
	 *   The info array.
	 */
	private static function toDrupalSeven(array $data): array
	{
		unset($data['type']);
		$dependencies = array_merge(
			is_array($data['dependencies'] ?? null) ? $data['dependencies'] : [],
			is_array($data['install'] ?? null) ? $data['install'] : [],
		);
		unset($data['install']);
		if ($dependencies !== []) {
			$data['dependencies'] = array_map(
				static fn(mixed $dependency): string => (string) preg_replace(
					'/^[^:\s(]+:/',
					'',
					(string) $dependency,
				),
				array_values($dependencies),
			);
		}
		return $data;
	}
}

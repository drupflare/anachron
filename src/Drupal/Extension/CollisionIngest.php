<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupflare\Anachron\Php\CollisionRenamer;

/**
 * Renames the functions of an aliased Drupal 7 module that collide with Drupal 11 core.
 *
 * The ingest script calls this once per aliased module, after the module is copied to its alias
 * directory. The caller decides whether the rename is on and which module is aliased. The files
 * are rewritten in place, so the directory must be the copy the site will serve.
 */
final class CollisionIngest
{
	private const FILES = '#\.(php|inc|module|install|theme|engine|profile)$#';

	private const SKIPPED = '#(^|/)(tests?|fixtures?)(/|$)#';

	/**
	 * Renames the colliding functions in every runtime file of one module.
	 *
	 * @param string $directory
	 *   The module's directory, absolute.
	 * @param array<int, string> $names
	 *   Functions that collide with Drupal 11 core, from the collision report.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 *   The `renamed` and `refused` rows: what was renamed and what stayed as written.
	 */
	public static function apply(string $directory, array $names): array
	{
		$files = self::read($directory);
		$renamed = [];
		$refused = [];
		$out = (new CollisionRenamer('anachron_', ModuleAliases::DISPATCHERS))->rename(
			$files,
			$names,
			$renamed,
			$refused,
		);
		foreach ($out as $path => $code) {
			if (
				$code !== $files[$path] &&
				file_put_contents($directory . '/' . $path, $code) === false
			) {
				throw new \RuntimeException("could not write renamed file $path");
			}
		}
		return ['renamed' => $renamed, 'refused' => $refused];
	}

	/**
	 * Reads the runtime PHP files of a module, keyed by their path inside it.
	 *
	 * @return array<string, string>
	 *   The source of each file, keyed by its path.
	 */
	private static function read(string $directory): array
	{
		$files = [];
		$walk = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
		);
		foreach ($walk as $file) {
			$path = substr($file->getPathname(), strlen(rtrim($directory, '/')) + 1);
			if (
				!$file->isFile() ||
				!preg_match(self::FILES, $path) ||
				preg_match(self::SKIPPED, $path)
			) {
				continue;
			}
			if (str_ends_with($path, '.api.php')) {
				continue;
			}
			$files[$path] = (string) file_get_contents($file->getPathname());
		}
		ksort($files);
		return $files;
	}
}

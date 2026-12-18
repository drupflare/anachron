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
	 *   Functions to rename: those that collide with Drupal 11 core, and those the module declares.
	 * @param array<int, string> $skip
	 *   Directories inside the directory to leave out, relative to it.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 *   The `renamed` and `refused` rows: what was renamed and what stayed as written.
	 */
	public static function apply(string $directory, array $names, array $skip = []): array
	{
		$files = self::read($directory, $skip);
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
	 * Lists the functions an aliased module declares under its Drupal 7 name.
	 *
	 * Each is renamed with the module, so a hook is found under the alias by module name, and so
	 * is a function a caller builds from the module name. A function in a module nested inside the
	 * directory, which has its own info file, keeps its name because its module is not renamed.
	 *
	 * @param string $directory
	 *   The module's directory, absolute.
	 * @param array<int, string> $legacy
	 *   The Drupal 7 machine names of the modules in the directory.
	 *
	 * @return array<int, string>
	 *   The function names, each starting with a legacy module name and an underscore.
	 */
	public static function declared(string $directory, array $legacy): array
	{
		$nested = [];
		$walk = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
		);
		foreach ($walk as $file) {
			$path = substr($file->getPathname(), strlen(rtrim($directory, '/')) + 1);
			$name = preg_replace('#\.info(\.yml)?$#', '', basename($path), -1, $count);
			if (
				$file->isFile() &&
				$count === 1 &&
				str_contains($path, '/') &&
				!in_array($name, $legacy, true)
			) {
				$nested[] = dirname($path);
			}
		}
		$names = [];
		foreach (self::read($directory, $nested) as $code) {
			foreach (self::functions($code) as $function) {
				foreach ($legacy as $module) {
					if (str_starts_with(strtolower($function), $module . '_')) {
						$names[] = $function;
						break;
					}
				}
			}
		}
		return array_values(array_unique($names));
	}

	/**
	 * Lists the named functions declared outside any class in a source string.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return array<int, string>
	 *   The function names.
	 */
	private static function functions(string $code): array
	{
		$tokens = token_get_all($code);
		$names = [];
		$depth = 0;
		$classes = [];
		$pendingClass = false;
		foreach ($tokens as $at => $token) {
			if (
				$token === '{' ||
				(is_array($token) &&
					in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
			) {
				$depth++;
				if ($pendingClass) {
					$classes[] = $depth;
					$pendingClass = false;
				}
			} elseif ($token === '}') {
				if ($classes !== [] && end($classes) === $depth) {
					array_pop($classes);
				}
				$depth--;
			} elseif (
				is_array($token) &&
				in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)
			) {
				$before = self::significant($tokens, $at, -1);
				$pendingClass = !(
					is_array($before) && in_array($before[0], [T_DOUBLE_COLON], true)
				);
			} elseif (is_array($token) && $token[0] === T_FUNCTION && $classes === []) {
				$name = self::significant($tokens, $at, 1, true);
				if (is_array($name) && $name[0] === T_STRING) {
					$names[] = $name[1];
				}
			}
		}
		return $names;
	}

	/**
	 * Finds the nearest token before or after an index that is not space, a comment or a reference mark.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $at
	 *   The index to start from.
	 * @param int $step
	 *   Use 1 to look after, -1 to look before.
	 * @param bool $skipReference
	 *   Whether to pass over the ampersand of a function returned by reference.
	 *
	 * @return string|array{int, string, int}|null
	 *   The token, or null at the end of the list.
	 */
	private static function significant(
		array $tokens,
		int $at,
		int $step,
		bool $skipReference = false,
	): string|array|null {
		$skipped = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
		if ($skipReference) {
			$skipped[] = T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG;
		}
		for ($k = $at + $step; isset($tokens[$k]); $k += $step) {
			if (!is_array($tokens[$k]) || !in_array($tokens[$k][0], $skipped, true)) {
				return $tokens[$k];
			}
		}
		return null;
	}

	/**
	 * Tells whether a path is inside one of the directories.
	 *
	 * @param string $path
	 *   A path inside the module.
	 * @param array<int, string> $directories
	 *   Directories relative to the module, or to the output root.
	 *
	 * @return bool
	 *   True when the path starts with a directory and a slash.
	 */
	private static function under(string $path, array $directories): bool
	{
		foreach ($directories as $directory) {
			if (str_starts_with($path, rtrim($directory, '/') . '/')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reads the runtime PHP files of a module, keyed by their path inside it.
	 *
	 * @param string $directory
	 *   The module's directory, absolute.
	 * @param array<int, string> $skip
	 *   Directories inside it to leave out.
	 *
	 * @return array<string, string>
	 *   The source of each file, keyed by its path.
	 */
	private static function read(string $directory, array $skip = []): array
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
				preg_match(self::SKIPPED, $path) ||
				self::under($path, $skip)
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

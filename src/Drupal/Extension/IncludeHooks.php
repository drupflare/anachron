<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Finds the hook implementations that live in the include files of a module.
 *
 * Drupal 7 modules keep hooks in `MODULE.views.inc` and similar files. Drupal 11.4 collects them
 * when it compiles the container, and Drupal 12 reads only `.module`, `.profile` and `.install`,
 * so this scan runs on both and the module handler adds what it finds to core's hook lists.
 */
final class IncludeHooks
{
	/**
	 * Hooks core does not register as implementations when it scans a file.
	 */
	private const SKIPPED_HOOKS = [
		'install',
		'install_tasks',
		'install_tasks_alter',
		'schema',
		'uninstall',
		'update_last_removed',
		'update_dependencies',
		'hook_info',
		'module_implements_alter',
		'requirements',
		'requirements_alter',
	];

	/**
	 * Directories core does not enter when it looks for hooks.
	 */
	private const SKIPPED_DIRECTORIES = ['tests', 'js', 'css'];

	/**
	 * Scans the include files of the given modules.
	 *
	 * @param array<string, string> $modules
	 *   Module directories, relative to the root, keyed by module name.
	 * @param string $root
	 *   The Drupal root.
	 *
	 * @return array<string, array<string, array{module: string, file: string}>>
	 *   The implementing module and the file relative to the root, by function name and hook.
	 */
	public static function scan(array $modules, string $root): array
	{
		if ($modules === []) {
			return [];
		}
		$names = array_map('strval', array_keys($modules));
		usort($names, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
		$all = self::pattern($names);
		$index = [];
		foreach ($modules as $module => $directory) {
			$own = self::pattern([(string) $module]);
			foreach (self::includeFiles($root . '/' . $directory) as $path) {
				$file = $directory . '/' . substr($path, strlen($root . '/' . $directory) + 1);
				foreach (self::functions((string) file_get_contents($path)) as $function) {
					if (
						preg_match($own, $function, $match) !== 1 &&
						preg_match($all, $function, $match) !== 1
					) {
						continue;
					}
					$hook = $match['hook'];
					if (
						in_array($hook, self::SKIPPED_HOOKS, true) ||
						preg_match('/update_\d+$/', $function) === 1
					) {
						continue;
					}
					$index[$hook][$function] ??= ['module' => $match['module'], 'file' => $file];
				}
			}
		}
		return $index;
	}

	/**
	 * Lists the functions declared at the top level of a PHP source string.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return string[]
	 *   The function names; methods and nested functions are not listed.
	 */
	public static function functions(string $code): array
	{
		if (!str_contains($code, 'function')) {
			return [];
		}
		$tokens = token_get_all($code);
		$depth = 0;
		$functions = [];
		foreach ($tokens as $index => $token) {
			if (
				$token === '{' ||
				(is_array($token) &&
					in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
			) {
				$depth++;
			} elseif ($token === '}') {
				$depth--;
			} elseif (is_array($token) && $token[0] === T_FUNCTION && $depth === 0) {
				$name = self::nameAfter($tokens, $index);
				if ($name !== null && !self::hasLegacyHookAttribute($tokens, $index)) {
					$functions[] = $name;
				}
			}
		}
		return $functions;
	}

	/**
	 * Builds the expression that splits a function name into module and hook.
	 *
	 * @param string[] $modules
	 *   Module names, longest first.
	 */
	private static function pattern(array $modules): string
	{
		$names = implode(
			'|',
			array_map(static fn(string $m): string => preg_quote($m, '/'), $modules),
		);
		return '/^(?<module>' . $names . ')_(?<hook>[a-zA-Z0-9_\x80-\xff]+)$/';
	}

	/**
	 * Lists the include files under a module directory, in a stable order.
	 *
	 * @return string[]
	 *   Absolute paths.
	 */
	private static function includeFiles(string $directory): array
	{
		if (!is_dir($directory)) {
			return [];
		}
		$files = [];
		$walk = static function (string $path) use (&$walk, &$files): void {
			$entries = scandir($path) ?: [];
			sort($entries);
			foreach ($entries as $entry) {
				if ($entry === '.' || $entry === '..') {
					continue;
				}
				$full = $path . '/' . $entry;
				if (is_dir($full)) {
					if (
						!in_array($entry, self::SKIPPED_DIRECTORIES, true) &&
						glob($full . '/*.info.yml') === []
					) {
						$walk($full);
					}
				} elseif (str_ends_with($entry, '.inc')) {
					$files[] = $full;
				}
			}
		};
		$walk($directory);
		return $files;
	}

	/**
	 * Tells whether a function carries the `LegacyHook` attribute.
	 *
	 * Core skips such a function when a class implements the hook, so listing it would give the
	 * module two implementations and `ModuleHandler::invoke()` refuses that.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $function
	 *   Index of the `function` token.
	 */
	private static function hasLegacyHookAttribute(array $tokens, int $function): bool
	{
		$i = $function - 1;
		while ($i >= 0) {
			$token = $tokens[$i];
			if (
				is_array($token) &&
				in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				$i--;
				continue;
			}
			if ($token !== ']') {
				return false;
			}
			$depth = 0;
			$names = [];
			for (; $i >= 0; $i--) {
				$part = $tokens[$i];
				if ($part === ']') {
					$depth++;
				} elseif ($part === '[' || (is_array($part) && $part[0] === T_ATTRIBUTE)) {
					$depth--;
					if ($depth === 0) {
						break;
					}
				} elseif (
					is_array($part) &&
					in_array($part[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
				) {
					$names[] = $part[1];
				}
			}
			if ($i < 0 || !is_array($tokens[$i]) || $tokens[$i][0] !== T_ATTRIBUTE) {
				return false;
			}
			foreach ($names as $name) {
				if ($name === 'LegacyHook' || str_ends_with($name, '\LegacyHook')) {
					return true;
				}
			}
			$i--;
		}
		return false;
	}

	/**
	 * Reads the function name after a `function` keyword.
	 *
	 * @param array<int, string|array{int, string, int}> $tokens
	 *   The token list.
	 * @param int $function
	 *   Index of the `function` token.
	 */
	private static function nameAfter(array $tokens, int $function): ?string
	{
		for ($i = $function + 1; $i < count($tokens); $i++) {
			$token = $tokens[$i];
			if (
				is_array($token) &&
				in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				continue;
			}
			if (
				$token === '&' ||
				(is_array($token) &&
					in_array(
						$token[0],
						[
							T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG,
							T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG,
						],
						true,
					))
			) {
				continue;
			}
			return is_array($token) && $token[0] === T_STRING ? $token[1] : null;
		}
		return null;
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

/**
 * Turns a parsed Drupal 7 `.info` array into the `.info.yml` a current core reads.
 *
 * The conversion is data only. A dependency on a core module Drupal 11 renamed is mapped, one on a
 * core module it removed is dropped, and a version constraint on a dependency is cut because no
 * extension here carries a Drupal 7 version. Everything dropped is returned beside the result, so a
 * report can say what the conversion changed.
 */
final class LegacyInfoConverter
{
	/**
	 * Drupal 7 core modules that Drupal 11 names differently.
	 */
	public const RENAMED = ['list' => 'options', 'menu' => 'menu_ui'];

	/**
	 * Drupal 11 modules a Drupal 7 module needs that its `.info` file does not name.
	 *
	 * Views' node data joins the `history` table, which only the history module creates.
	 */
	private const ADDED_DEPENDENCIES = ['views' => ['history']];

	/**
	 * Drupal 7 core modules with no Drupal 11 module of the same job.
	 */
	public const REMOVED = [
		'blog',
		'color',
		'dashboard',
		'field_sql_storage',
		'number',
		'openid',
		'overlay',
		'php',
		'poll',
		'profile',
		'trigger',
	];

	/**
	 * Keys copied to the result as they are.
	 */
	private const KEPT = [
		'name',
		'description',
		'package',
		'version',
		'project',
		'configure',
		'hidden',
		'base theme',
		'engine',
		'regions',
		'files',
	];

	/**
	 * Extensions of the files a module keeps at the top of its directory.
	 */
	private const ENTRY = ['info', 'module', 'install', 'theme', 'profile'];

	/**
	 * Keys the conversion handles itself or that Drupal 11 reads with a different meaning.
	 */
	private const SET_ASIDE = [
		'type',
		'core',
		'core_version_requirement',
		'dependencies',
		'stylesheets',
		'scripts',
		'lifecycle',
		'libraries',
		'libraries-override',
		'libraries-extend',
		'stylesheets-remove',
	];

	/**
	 * Decides whether an extension is a module, a theme or a profile.
	 *
	 * @param array<string, mixed> $info
	 *   The parsed `.info` array.
	 * @param list<string> $extensions
	 *   The file extensions of the files beside the info file, such as `module` or `profile`.
	 */
	public static function kind(array $info, array $extensions): string
	{
		if (in_array('profile', $extensions, true)) {
			return 'profile';
		}
		if (in_array('module', $extensions, true)) {
			return 'module';
		}
		foreach (['engine', 'regions', 'stylesheets', 'base theme'] as $key) {
			if (isset($info[$key])) {
				return 'theme';
			}
		}
		return 'module';
	}

	/**
	 * Converts one parsed info array.
	 *
	 * @param array<string, mixed> $info
	 *   The parsed `.info` array.
	 * @param string $type
	 *   One of `module`, `theme` or `profile`.
	 * @param array<string, string> $aliases
	 *   Drupal 7 machine names mapped to the names their renamed modules take. Only the modules
	 *   that moved belong here, so a dependency on a module that stayed keeps its name.
	 * @param string $machineName
	 *   The Drupal 7 machine name of the module. When it is in $aliases, its entry files in
	 *   `files[]` take the alias too. Empty for no rewrite.
	 *
	 * @return array{info: array<string, mixed>, dropped: list<string>}
	 *   The `.info.yml` content and the keys and dependencies the conversion removed.
	 */
	public static function convert(
		array $info,
		string $type,
		array $aliases = [],
		string $machineName = '',
	): array {
		$dropped = [];
		$out = ['type' => $type];
		foreach (self::KEPT as $key) {
			if (isset($info[$key])) {
				$out[$key] = $info[$key];
			}
		}
		// a module reads its own keys back through system_rebuild_module_data(), such as `features`
		foreach ($info as $key => $value) {
			if (!isset($out[$key]) && !in_array($key, self::SET_ASIDE, true) && $value !== []) {
				$out[$key] = $value;
			}
		}
		$out += ['name' => 'Converted extension'];
		// Drupal 7 allowed a theme with no base theme and no key; Drupal 11 refuses the missing key
		if ($type === 'theme') {
			$out += ['base theme' => false];
		}
		$dependencies = [];
		if (isset($info['dependencies']) && is_array($info['dependencies'])) {
			foreach ($info['dependencies'] as $dependency) {
				$name = self::dependencyName((string) $dependency);
				if (in_array($name, self::REMOVED, true)) {
					$dropped[] = "dependencies: $name";
					continue;
				}
				$name = self::RENAMED[$name] ?? $name;
				$name = $aliases[$name] ?? $name;
				if (!in_array($name, $dependencies, true)) {
					$dependencies[] = $name;
				}
			}
		}
		foreach (self::ADDED_DEPENDENCIES[$machineName] ?? [] as $name) {
			if (!in_array($name, $dependencies, true)) {
				$dependencies[] = $name;
			}
		}
		if ($dependencies !== []) {
			$out['dependencies'] = $dependencies;
		}
		if (isset($aliases[$machineName], $out['files']) && is_array($out['files'])) {
			$out['files'] = array_map(
				static fn(string $file): string => self::entryFile(
					$file,
					$machineName,
					$aliases[$machineName],
				),
				$out['files'],
			);
		}
		foreach (['stylesheets', 'scripts'] as $key) {
			if (isset($info[$key])) {
				$dropped[] = $key;
			}
		}
		return ['info' => $out, 'dropped' => $dropped];
	}

	/**
	 * Gives the alias to an entry file of a moved module, such as `views_ui.module`.
	 *
	 * Any other file keeps its name.
	 */
	private static function entryFile(string $file, string $legacy, string $alias): string
	{
		$extension = pathinfo($file, PATHINFO_EXTENSION);
		if ($file !== "$legacy.$extension" || !in_array($extension, self::ENTRY, true)) {
			return $file;
		}
		return "$alias.$extension";
	}

	/**
	 * Cuts the version constraint off a dependency, so `views (>=3.0)` reads `views`.
	 */
	public static function dependencyName(string $dependency): string
	{
		$name = trim(explode('(', $dependency)[0]);
		return trim(explode(':', $name)[count(explode(':', $name)) - 1]);
	}

	/**
	 * Writes an info array as YAML.
	 *
	 * @param array<string, mixed> $info
	 *   Strings, booleans, integers and nested arrays of them.
	 */
	public static function toYaml(array $info): string
	{
		return self::emit($info, 0);
	}

	/**
	 * Writes one level of an info array as YAML.
	 *
	 * @param array<mixed> $value
	 *   The level to write.
	 * @param int $depth
	 *   How many two-space indents the level sits at.
	 */
	private static function emit(array $value, int $depth): string
	{
		$pad = str_repeat('  ', $depth);
		$list = array_is_list($value);
		$out = '';
		foreach ($value as $key => $item) {
			if (is_array($item)) {
				$out .= $pad . self::key((string) $key) . ":\n" . self::emit($item, $depth + 1);
				continue;
			}
			$out .= $list
				? $pad . '- ' . self::scalar($item) . "\n"
				: $pad . self::key((string) $key) . ': ' . self::scalar($item) . "\n";
		}
		return $out;
	}

	/**
	 * Writes a mapping key, plain when YAML reads it back as the same string.
	 *
	 * Core finds an extension by matching an unquoted `type:` line, so a quoted key hides it.
	 */
	private static function key(string $key): string
	{
		$plain =
			preg_match('/^[A-Za-z_](?:[A-Za-z0-9_ .-]*[A-Za-z0-9_.-])?$/', $key) === 1 &&
			!in_array(strtolower($key), ['true', 'false', 'null', 'yes', 'no', 'on', 'off'], true);
		return $plain ? $key : self::scalar($key);
	}

	/**
	 * Writes a scalar as YAML: booleans and integers plain, everything else single quoted.
	 */
	private static function scalar(mixed $value): string
	{
		if (is_bool($value)) {
			return $value ? 'true' : 'false';
		}
		if (is_int($value)) {
			return (string) $value;
		}
		return "'" . str_replace("'", "''", str_replace(["\r", "\n"], ' ', (string) $value)) . "'";
	}
}

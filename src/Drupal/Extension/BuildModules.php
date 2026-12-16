<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use function call_user_func_array;

final class BuildModules
{
	/** @var array<string, true>|null */
	private static ?array $names = null;

	/** @var array<string, string>|null */
	private static ?array $files = null;

	/**
	 * @param array<string, array{pathname?: string, filename?: string}> $modules
	 */
	public static function record(array $modules, ?string $root = null): void
	{
		self::$names = array_fill_keys(array_map('strval', array_keys($modules)), true);
		self::$files = null;
		if ($root === null) {
			return;
		}
		foreach ($modules as $name => $module) {
			if (!empty($module['pathname']) && !empty($module['filename'])) {
				$dir = dirname($module['pathname']);
				self::$files[(string) $name] = "$root/$dir/" . $module['filename'];
			}
		}
	}

	public static function reset(): void
	{
		self::$names = null;
		self::$files = null;
	}

	/** @return string[]|null */
	public static function names(): ?array
	{
		return self::$names === null ? null : array_keys(self::$names);
	}

	/** null when no container is being compiled, so the caller asks the module handler */
	public static function has(string $module): ?bool
	{
		return self::$names === null ? null : isset(self::$names[$module]);
	}

	/**
	 * Tells whether a module of the build list implements a hook, reading its .module file.
	 *
	 * Drupal 7 loaded every module file at bootstrap; the build reads them the same way.
	 */
	public static function hasHook(string $module, string $hook): bool
	{
		if (self::has($module) !== true) {
			return false;
		}
		self::load($module);
		return function_exists($module . '_' . $hook);
	}

	/**
	 * The modules of the build list that implement a hook, in build-list order.
	 *
	 * @return string[]
	 */
	public static function implementations(string $hook): array
	{
		return array_values(
			array_filter(
				self::names() ?? [],
				static fn(string $module): bool => self::hasHook($module, $hook),
			),
		);
	}

	/**
	 * Calls a module's hook implementation, or returns null when it has none, as Drupal 7 did.
	 *
	 * @param array<int, mixed> $args
	 */
	public static function invoke(string $module, string $hook, array $args): mixed
	{
		return self::hasHook($module, $hook)
			? call_user_func_array($module . '_' . $hook, $args)
			: null;
	}

	/**
	 * Requires a module's .module file once. Without the app root the file cannot be found.
	 */
	private static function load(string $module): void
	{
		if (self::$files === null) {
			throw new \BadFunctionCallException(
				'module code cannot be read while the container compiles: the build did not record the app root',
			);
		}
		$file = self::$files[$module] ?? null;
		if ($file !== null && is_file($file)) {
			require_once $file;
		}
	}
}

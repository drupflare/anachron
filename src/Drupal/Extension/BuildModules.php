<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

final class BuildModules
{
	/** @var array<string, true>|null */
	private static ?array $names = null;

	/**
	 * @param array<string, mixed> $modules
	 */
	public static function record(array $modules): void
	{
		self::$names = array_fill_keys(array_map('strval', array_keys($modules)), true);
	}

	public static function reset(): void
	{
		self::$names = null;
	}

	/** null when no container is being compiled, so the caller asks the module handler */
	public static function has(string $module): ?bool
	{
		return self::$names === null ? null : isset(self::$names[$module]);
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Php;

/**
 * The shims that fired in this process and what each one did to the legacy call.
 */
final class CompatibilityRecord
{
	public const PRESERVED = 'preserved';
	public const CHANGED = 'changed';
	public const REFUSED = 'refused';

	/**
	 * The entries in the order they fired, newest last.
	 *
	 * @var list<array{shim: string, outcome: string, detail: string}>
	 */
	private static array $entries = [];

	/**
	 * Records that a shim fired.
	 *
	 * @param string $shim
	 *   The shim's name.
	 * @param string $outcome
	 *   One of the outcome constants.
	 * @param string $detail
	 *   What it did to this call.
	 */
	public static function note(string $shim, string $outcome, string $detail = ''): void
	{
		self::$entries[] = ['shim' => $shim, 'outcome' => $outcome, 'detail' => $detail];
		// a persistent process keeps the newest entries only
		if (count(self::$entries) > 500) {
			array_shift(self::$entries);
		}
	}

	/**
	 * Lists the entries recorded so far.
	 *
	 * @return list<array{shim: string, outcome: string, detail: string}>
	 *   The entries, oldest first.
	 */
	public static function all(): array
	{
		return self::$entries;
	}

	/**
	 * Forgets every entry.
	 */
	public static function reset(): void
	{
		self::$entries = [];
	}
}

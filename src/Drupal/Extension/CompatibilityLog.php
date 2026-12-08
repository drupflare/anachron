<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Cache\Cache;
use Drupflare\Anachron\Drupal\Switches;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * Logs the shim outcomes a site owner can act on to the anachron channel.
 *
 * By default only a refusal is logged, at notice level, because a refusal is where Drupal 7
 * behavior was not reproduced. `anachron_log_compatibility` set to `all` adds the changed and
 * preserved outcomes at debug level, and `off` logs nothing. Each distinct outcome is logged once
 * per process and once per cache lifetime, so a host that starts a process per request does not
 * write a row per request. The record itself lives in process memory.
 */
final class CompatibilityLog
{
	private const LIMIT = 2000;

	/**
	 * The outcomes already logged, keyed by their text.
	 *
	 * @var array<string, true>
	 */
	private static array $seen = [];

	/**
	 * The setting's value, read once per process.
	 */
	private static ?string $mode = null;

	/**
	 * Starts logging the shim outcomes the record takes.
	 */
	public static function listen(): void
	{
		CompatibilityRecord::listen(self::log(...));
	}

	/**
	 * Logs one outcome unless the setting excludes it, it was logged before or no container exists.
	 *
	 * @param array{shim: string, outcome: string, detail: string} $entry
	 *   The record entry.
	 */
	public static function log(array $entry): void
	{
		if (!\Drupal::hasContainer()) {
			return;
		}
		self::$mode ??= Switches::value(Switches::LOG_COMPATIBILITY, 'refused');
		$refused = $entry['outcome'] === CompatibilityRecord::REFUSED;
		if (self::$mode === 'off' || (self::$mode !== 'all' && !$refused)) {
			return;
		}
		$key = implode('|', $entry);
		if (isset(self::$seen[$key]) || count(self::$seen) >= self::LIMIT) {
			return;
		}
		self::$seen[$key] = true;
		try {
			$cid = 'anachron:log:' . md5($key);
			if (\Drupal::cache()->get($cid)) {
				return;
			}
			\Drupal::cache()->set($cid, true, Cache::PERMANENT);
			\Drupal::logger('anachron')->log(
				$refused ? 'notice' : 'debug',
				'@outcome by @shim: @detail',
				[
					'@outcome' => $entry['outcome'],
					'@shim' => $entry['shim'],
					'@detail' => $entry['detail'],
				],
			);
		} catch (\Throwable) {
			// a logger that fails must not fail the legacy call that was being recorded
		}
	}

	/**
	 * Forgets which outcomes were logged and the setting that was read.
	 */
	public static function forget(): void
	{
		self::$seen = [];
		self::$mode = null;
	}
}

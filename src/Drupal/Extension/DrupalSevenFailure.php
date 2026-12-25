<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * Keeps a Drupal 7 implementation that throws from stopping the request, and records why.
 *
 * Drupal 7 code is written for a runtime that warned and carried on; a throw here is the
 * compatibility gap, not the site's failure. The caller supplies the value to continue with.
 */
final class DrupalSevenFailure
{
	/**
	 * True while a skip is being logged, so a failure inside the logger is not logged again.
	 */
	private static bool $logging = false;

	/**
	 * Runs an implementation; on a throw, records it and returns the fallback.
	 *
	 * @param string $where
	 *   What was running, such as `node_view` or `failing_module node_view`.
	 * @param callable $implementation
	 *   The Drupal 7 implementation.
	 * @param array<int, mixed> $args
	 *   The arguments; references stay references.
	 * @param mixed $fallback
	 *   The value to continue with after a throw.
	 */
	public static function run(
		string $where,
		callable $implementation,
		array $args,
		mixed $fallback,
	): mixed {
		try {
			return $implementation(...$args);
		} catch (\Throwable $error) {
			self::record($where, $error);
			return $fallback;
		}
	}

	/**
	 * Records a throw from a Drupal 7 implementation with its class, place and message.
	 */
	public static function record(string $where, \Throwable $error): void
	{
		$detail = sprintf(
			'%s raised %s at %s:%d: %s',
			$where,
			get_class($error),
			$error->getFile(),
			$error->getLine(),
			$error->getMessage(),
		);
		CompatibilityRecord::note('drupal 7 implementation', CompatibilityRecord::REFUSED, $detail);
		self::log($detail, $error->getTraceAsString());
	}

	/**
	 * Writes the skip to the site log, which outlives the request that the record does not.
	 */
	private static function log(string $detail, string $trace): void
	{
		// a logger runs hooks, and one of those may be what is failing
		if (self::$logging || !\Drupal::hasContainer() || !\Drupal::hasService('logger.factory')) {
			return;
		}
		self::$logging = true;
		try {
			\Drupal::logger('anachron')->error('Skipped: @detail', [
				'@detail' => $detail,
				'@trace' => $trace,
			]);
		} finally {
			self::$logging = false;
		}
	}
}

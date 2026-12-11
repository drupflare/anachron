<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Php;

/**
 * Times the phases of a request when a site asks for it.
 *
 * A request that dies leaves its last phase in a log that outlives the request. Nothing is
 * measured until a sink is set. A phase that is announced writes a line when it begins, so the last
 * line names the phase that was running when the process went away. Other phases write one line
 * when they end, and only if they were slow or grew memory.
 */
final class PhaseTrace
{
	private const MAX_LINES = 1200;

	/**
	 * Whether {@see self::call()} writes.
	 */
	private static bool $window = false;

	/**
	 * Where a line goes, or null while tracing is off.
	 */
	private static ?\Closure $sink = null;

	/**
	 * How many lines this process has written.
	 */
	private static int $lines = 0;

	/**
	 * Starts tracing into a sink.
	 *
	 * @param \Closure(string): void $sink
	 *   Receives each line.
	 */
	public static function enable(\Closure $sink): void
	{
		self::$sink = $sink;
		self::$lines = 0;
	}

	/**
	 * Stops tracing.
	 */
	public static function disable(): void
	{
		self::$sink = null;
		self::$window = false;
	}

	/**
	 * Tells whether tracing is on.
	 */
	public static function enabled(): bool
	{
		return self::$sink !== null;
	}

	/**
	 * Runs a phase and, when tracing is on, records how long it took and what it did to memory.
	 *
	 * @param string $label
	 *   Names the phase.
	 * @param \Closure(): mixed $run
	 *   The phase.
	 * @param bool $announce
	 *   Whether to write a line before it runs and another after it, whatever it costs.
	 *
	 * @return mixed
	 *   What the phase returned.
	 */
	public static function around(string $label, \Closure $run, bool $announce = false): mixed
	{
		if (self::$sink === null) {
			return $run();
		}
		$start = hrtime(true);
		$before = memory_get_usage();
		if ($announce) {
			self::emit(
				sprintf('begin %s usage=%d peak=%d', $label, $before, memory_get_peak_usage()),
			);
		}
		try {
			return $run();
		} finally {
			$ms = (hrtime(true) - $start) / 1e6;
			$after = memory_get_usage();
			if ($announce || $ms >= 50 || $after - $before >= 1048576) {
				self::emit(
					sprintf(
						'end %s %.0fms mem%+d usage=%d peak=%d',
						$label,
						$ms,
						$after - $before,
						$after,
						memory_get_peak_usage(),
					),
				);
			}
		}
	}

	/**
	 * Opens or closes the window in which {@see self::call()} writes.
	 */
	public static function window(bool $open): void
	{
		self::$window = $open;
	}

	/**
	 * Writes one line now, but only inside an open window.
	 *
	 * Shims call this on every use; a request that dies inside a phase then names the last calls.
	 */
	public static function call(string $line): void
	{
		if (self::$window) {
			self::emit($line);
		}
	}

	/**
	 * Writes one line now, when tracing is on.
	 */
	public static function note(string $line): void
	{
		self::emit($line);
	}

	/**
	 * Hands a line to the sink, up to the cap.
	 */
	private static function emit(string $line): void
	{
		if (self::$sink === null || self::$lines > self::MAX_LINES) {
			return;
		}
		self::$lines++;
		(self::$sink)(self::$lines > self::MAX_LINES ? 'trace line limit reached' : $line);
	}
}

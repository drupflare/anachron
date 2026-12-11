<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupflare\Anachron\Php\PhaseTrace;

/**
 * Stops legacy hook calls that nest without end.
 *
 * Drupal 7 hook chains do not nest this deep, and one call does not contain itself this many times.
 * Without a limit a cycle grows the stack until the host's memory cap, with no message; this throws
 * with the calls at the top of the stack and the PHP frames that led there.
 *
 * With `$conf['anachron_hook_profile']` set it also writes, every 100 nested calls, the time each
 * marked segment took, so a deep cycle can be read as time per level and per kind of work.
 */
final class HookDepthGuard
{
	public const MAX_DEPTH = 64;

	public const MAX_REPEAT = 8;

	private const PROFILE_EVERY = 100;

	/**
	 * The hook calls now running, outermost first.
	 *
	 * @var list<string>
	 */
	private static array $stack = [];

	/**
	 * Nested calls started since the profile began.
	 */
	private static int $levels = 0;

	/**
	 * The time of the profile's first call, in nanoseconds.
	 */
	private static int $began = 0;

	/**
	 * The time of the latest mark, in nanoseconds.
	 */
	private static int $last = 0;

	/**
	 * Nanoseconds spent in each marked segment since the last line.
	 *
	 * @var array<string, int>
	 */
	private static array $segments = [];

	/**
	 * Records a hook call that is starting.
	 *
	 * @throws \LogicException
	 *   When more than the depth limit calls are running, or one call is running the repeat limit.
	 */
	public static function enter(string $call): void
	{
		self::$stack[] = $call;
		if (self::profiling()) {
			self::$levels++;
			self::mark('plugin-and-hook-work');
			if (self::$levels % self::PROFILE_EVERY === 0) {
				self::report($call);
			}
		}
		$limits = self::limits();
		$repeats = count(array_keys(self::$stack, $call, true));
		if (count(self::$stack) <= $limits[0] && $repeats <= $limits[1]) {
			return;
		}
		$tail = implode(' > ', array_slice(self::$stack, -12));
		$frames = self::frames();
		self::$stack = [];
		throw new \LogicException(
			"legacy hook calls nested too deep or repeating ($call x$repeats), ending: $tail; frames: $frames",
		);
	}

	/**
	 * Records that the latest hook call has ended.
	 */
	public static function leave(): void
	{
		array_pop(self::$stack);
	}

	/**
	 * Forgets every running call, for a new request.
	 */
	public static function reset(): void
	{
		self::$stack = [];
		self::$levels = 0;
		self::$began = 0;
		self::$last = 0;
		self::$segments = [];
	}

	/**
	 * Adds the time since the previous mark to the named segment, when profiling.
	 */
	public static function mark(string $segment): void
	{
		if (!self::profiling()) {
			return;
		}
		$now = hrtime(true);
		if (self::$began === 0) {
			self::$began = $now;
			self::$last = $now;
		}
		self::$segments[$segment] = (self::$segments[$segment] ?? 0) + ($now - self::$last);
		self::$last = hrtime(true);
	}

	/**
	 * Tells whether the profile is on.
	 */
	private static function profiling(): bool
	{
		return !empty($GLOBALS['conf']['anachron_hook_profile']) && PhaseTrace::enabled();
	}

	/**
	 * Reads the depth and repeat limits, which a site can raise to watch a deep cycle.
	 *
	 * @return array{0: int, 1: int}
	 *   The depth limit and the repeat limit.
	 */
	private static function limits(): array
	{
		$depth = $GLOBALS['conf']['anachron_hook_depth_limit'] ?? null;
		$repeat = $GLOBALS['conf']['anachron_hook_repeat_limit'] ?? null;
		return [
			is_int($depth) && $depth > 0 ? $depth : self::MAX_DEPTH,
			is_int($repeat) && $repeat > 0 ? $repeat : self::MAX_REPEAT,
		];
	}

	/**
	 * Writes the profile line and starts the next interval.
	 */
	private static function report(string $call): void
	{
		$parts = [];
		foreach (self::$segments as $name => $ns) {
			$parts[] = $name . '=' . round($ns / 1e6) . 'ms';
		}
		PhaseTrace::note(
			sprintf(
				'hook profile levels=%d depth=%d at=%dms %s [%s]',
				self::$levels,
				count(self::$stack),
				(int) ((hrtime(true) - self::$began) / 1e6),
				$call,
				implode(' ', $parts),
			),
		);
		self::$segments = [];
	}

	/**
	 * Names the PHP frames between the first repeat and the call that tripped the limit.
	 */
	private static function frames(): string
	{
		$out = [];
		foreach (array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60), 1) as $frame) {
			$out[] =
				($frame['class'] ?? '') .
				($frame['type'] ?? '') .
				$frame['function'] .
				'@' .
				basename($frame['file'] ?? '?') .
				':' .
				($frame['line'] ?? 0);
		}
		return implode(' < ', $out);
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal;

use BadMethodCallException;
use Drupal\Core\Site\Settings;

/**
 * The opt-in switches a legacy site turns on.
 *
 * Every one is off unless the site sets it, either in `$settings` or in `$GLOBALS['conf']`, which a
 * library can set before settings load.
 */
final class Switches
{
	public const IGNORE_CORE_REQUIREMENT = 'anachron_ignore_core_requirement';

	public const IGNORE_NEWER_EQUIVALENT_UPDATES = 'anachron_ignore_newer_equivalent_updates';

	public const LEGACY_FIELD_ACCESS = 'anachron_legacy_field_access';

	/**
	 * Which shim outcomes reach the log: `off`, `refused` (the default) or `all`.
	 */
	public const LOG_COMPATIBILITY = 'anachron_log_compatibility';

	/**
	 * Writes the time and memory of the phases of a cache flush and of slow hooks to the log.
	 */
	public const TRACE_PHASES = 'anachron_trace_phases';

	/**
	 * Reads a setting that holds a word, not an on or off.
	 *
	 * @param string $name
	 *   The setting key.
	 * @param string $default
	 *   The value when the key is not set.
	 *
	 * @return string
	 *   The setting, in lower case.
	 */
	public static function value(string $name, string $default): string
	{
		$value = $GLOBALS['conf'][$name] ?? null;
		if ($value === null) {
			try {
				$value = Settings::get($name);
			} catch (BadMethodCallException) {
				$value = null;
			}
		}
		return is_string($value) && $value !== '' ? strtolower($value) : $default;
	}

	/**
	 * Tells whether a switch is on.
	 *
	 * @param string $name
	 *   The switch key.
	 *
	 * @return bool
	 *   True when the key is set to a truthy value.
	 */
	public static function on(string $name): bool
	{
		if (!empty($GLOBALS['conf'][$name])) {
			return true;
		}
		try {
			return (bool) Settings::get($name, false);
		} catch (BadMethodCallException) {
			return false;
		}
	}
}

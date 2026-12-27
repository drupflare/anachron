<?php

/**
 * @file
 * Functions PHP removed, defined again under their original names.
 *
 * The `legacy_` functions stand in for calls PHP 8 made fatal on a value PHP 7 only warned about.
 * SyntaxRewriter renames those calls to them.
 *
 * Old CMS code still calls these. Each definition is guarded, so a host that already
 * defines the name wins. Nothing here imports a CMS class: this file moves to its own
 * package when a second CMS needs it.
 *
 * No strict_types here: a helper passes its arguments to the native function, which has to coerce
 * them as it would have at the call it replaced.
 */

use Drupflare\Anachron\Php\RuntimeFunction;

if (!function_exists('each')) {
	/**
	 * Returns the current key and value of an array and advances the pointer.
	 *
	 * @param array<mixed> $array
	 *   The array to read, by reference.
	 *
	 * @return array<mixed>|false
	 *   The pair as both [0, 1] and ['key', 'value'], or false past the end.
	 */
	function each(array &$array): array|false
	{
		$key = key($array);
		if ($key === null) {
			return false;
		}
		$value = current($array);
		next($array);
		return [1 => $value, 'value' => $value, 0 => $key, 'key' => $key];
	}
}

if (!function_exists('legacy_each')) {
	/**
	 * Returns each() for a list() assignment, which warns on false since PHP 8.5.
	 *
	 * @param array<mixed> $array
	 *   The array to read, by reference.
	 *
	 * @return array<mixed>|null
	 *   The pair, or null past the end, which ends a loop as false did.
	 */
	function legacy_each(array &$array): ?array
	{
		return each($array) ?: null;
	}
}

if (!function_exists('get_magic_quotes_gpc')) {
	/**
	 * Reports magic quotes for request data, which PHP removed in 8.0.
	 *
	 * @return bool
	 *   Always false.
	 */
	function get_magic_quotes_gpc(): bool
	{
		return false;
	}
}

if (!function_exists('get_magic_quotes_runtime')) {
	/**
	 * Reports magic quotes for runtime data, which PHP removed in 8.0.
	 *
	 * @return bool
	 *   Always false.
	 */
	function get_magic_quotes_runtime(): bool
	{
		return false;
	}
}

if (!function_exists('set_magic_quotes_runtime')) {
	/**
	 * Accepts a request to change runtime magic quotes, which no longer exist.
	 *
	 * @param bool|int $new_setting
	 *   The requested setting.
	 *
	 * @return bool
	 *   True when asked to disable them, false when asked to enable them.
	 */
	function set_magic_quotes_runtime(bool|int $new_setting): bool
	{
		return !$new_setting;
	}
}

if (!function_exists('legacy_warn')) {
	/**
	 * Raises the warning PHP 7 raised for a call that PHP 8 refuses.
	 */
	function legacy_warn(string $message): void
	{
		trigger_error($message, E_USER_WARNING);
	}
}

if (!function_exists('legacy_stream')) {
	/**
	 * Checks that a stream argument is a resource, warning as PHP 7 did when it is not.
	 */
	function legacy_stream(string $function, mixed $stream): bool
	{
		if (is_resource($stream)) {
			return true;
		}
		legacy_warn(
			sprintf(
				'%s(): expects parameter 1 to be resource, %s given',
				$function,
				get_debug_type($stream),
			),
		);
		return false;
	}
}

if (!function_exists('legacy_array_arg')) {
	/**
	 * Checks that an argument is an array, warning as PHP 7 did when it is not.
	 */
	function legacy_array_arg(string $function, int $position, mixed $value): bool
	{
		if (is_array($value)) {
			return true;
		}
		legacy_warn(
			sprintf(
				'%s(): Argument #%d must be of type array, %s given',
				$function,
				$position,
				get_debug_type($value),
			),
		);
		return false;
	}
}

if (!function_exists('legacy_is_string')) {
	/**
	 * Tells whether a value is a string as PHP 5 code saw one, where t() returned a string.
	 *
	 * Only an object shaped like translated markup counts: a string cast and a JSON form, and no
	 * array access. SimpleXMLElement and a registry have a string cast too, and are not strings.
	 */
	function legacy_is_string(mixed $value): bool
	{
		return is_string($value) ||
			($value instanceof Stringable &&
				$value instanceof JsonSerializable &&
				!($value instanceof ArrayAccess));
	}
}

if (!function_exists('legacy_count')) {
	/**
	 * Counts a value as PHP 7 did: 0 for null, 1 for another scalar, with a warning.
	 */
	function legacy_count(mixed $value, int $mode = COUNT_NORMAL): int
	{
		if (is_array($value) || $value instanceof Countable) {
			return $mode === COUNT_RECURSIVE ? count($value, COUNT_RECURSIVE) : count($value);
		}
		legacy_warn('count(): Parameter must be an array or an object that implements Countable');
		return $value === null ? 0 : 1;
	}
}

if (!function_exists('legacy_implode')) {
	/**
	 * Joins an array, accepting PHP 7's order of the array first and the glue second.
	 */
	function legacy_implode(mixed $separator, mixed $array = null): string
	{
		if (is_array($separator)) {
			// some php releases refuse implode($pieces, null)
			return implode(is_string($array) ? $array : '', $separator);
		}
		return implode($separator, $array);
	}
}

if (!function_exists('legacy_in_array')) {
	/**
	 * Searches an array, returning null with a warning for a value that is not an array.
	 */
	function legacy_in_array(mixed $needle, mixed $haystack, bool $strict = false): ?bool
	{
		if (!legacy_array_arg('in_array', 2, $haystack)) {
			return null;
		}
		return in_array($needle, $haystack, $strict);
	}
}

if (!function_exists('legacy_array_keys')) {
	/**
	 * Returns the keys of an array, returning null with a warning for a value that is not an array.
	 */
	function legacy_array_keys(mixed $array, mixed ...$search): ?array
	{
		if (!legacy_array_arg('array_keys', 1, $array)) {
			return null;
		}
		return array_keys($array, ...$search);
	}
}

if (!function_exists('legacy_array_values')) {
	/**
	 * Returns an array's values, or null with a warning for a value that is not an array.
	 */
	function legacy_array_values(mixed $array): ?array
	{
		if (!legacy_array_arg('array_values', 1, $array)) {
			return null;
		}
		return array_values($array);
	}
}

if (!function_exists('legacy_array_merge')) {
	/**
	 * Merges arrays, returning null with a warning when any argument is not an array.
	 */
	function legacy_array_merge(mixed ...$arrays): ?array
	{
		foreach ($arrays as $position => $array) {
			if (!legacy_array_arg('array_merge', $position + 1, $array)) {
				return null;
			}
		}
		return array_merge(...$arrays);
	}
}

if (!function_exists('legacy_array_key_exists')) {
	/**
	 * Tests a key, reading an object's properties as PHP 7 did.
	 */
	function legacy_array_key_exists(mixed $key, mixed $array): ?bool
	{
		if (is_object($array)) {
			return array_key_exists($key, (array) $array);
		}
		if (!legacy_array_arg('array_key_exists', 2, $array)) {
			return null;
		}
		return array_key_exists($key, $array);
	}
}

if (!function_exists('legacy_fgetcsv')) {
	/**
	 * Reads a CSV row, returning null with a warning for a value that is not a stream.
	 */
	function legacy_fgetcsv(mixed $stream, mixed ...$args): array|false|null
	{
		return legacy_stream('fgetcsv', $stream) ? fgetcsv($stream, ...$args) : null;
	}
}

if (!function_exists('legacy_fgets')) {
	/**
	 * Reads a line, returning null with a warning for a value that is not a stream.
	 */
	function legacy_fgets(mixed $stream, mixed ...$args): string|false|null
	{
		return legacy_stream('fgets', $stream) ? fgets($stream, ...$args) : null;
	}
}

if (!function_exists('legacy_fread')) {
	/**
	 * Reads bytes, returning null with a warning for a value that is not a stream.
	 */
	function legacy_fread(mixed $stream, mixed ...$args): string|false|null
	{
		return legacy_stream('fread', $stream) ? fread($stream, ...$args) : null;
	}
}

if (!function_exists('legacy_fwrite')) {
	/**
	 * Writes bytes, returning null with a warning for a value that is not a stream.
	 */
	function legacy_fwrite(mixed $stream, mixed ...$args): int|false|null
	{
		return legacy_stream('fwrite', $stream) ? fwrite($stream, ...$args) : null;
	}
}

if (!function_exists('legacy_fclose')) {
	/**
	 * Closes a stream, returning null with a warning for a value that is not a stream.
	 */
	function legacy_fclose(mixed $stream): bool|null
	{
		return legacy_stream('fclose', $stream) ? fclose($stream) : null;
	}
}

if (!function_exists('legacy_set_error_handler')) {
	/**
	 * Sets an error handler and passes it the fifth argument PHP 8 dropped, the variables, empty.
	 */
	function legacy_set_error_handler(?callable $callback, mixed ...$levels): mixed
	{
		return set_error_handler(
			$callback === null
				? null
				: static function (
					int $level,
					string $message,
					string $file = '',
					int $line = 0,
				) use ($callback) {
					// php 8 raised these from notices; old handlers that throw would now halt
					$promoted =
						'/^(Undefined |Attempt to read property|Trying to access array offset)/';
					if ($level === E_WARNING && preg_match($promoted, $message) === 1) {
						return false;
					}
					return $callback($level, $message, $file, $line, []);
				},
			...$levels,
		);
	}
}

if (!function_exists('legacy_positional')) {
	/**
	 * Drops the string keys of an argument array, which PHP 7 ignored and PHP 8 reads as names.
	 */
	function legacy_positional(mixed $args): mixed
	{
		return is_array($args) ? array_values($args) : $args;
	}
}

if (!function_exists('legacy_arrays')) {
	/**
	 * Checks that each argument from a position on is an array, warning for the first that is not.
	 */
	function legacy_arrays(string $function, int $position, mixed ...$values): bool
	{
		foreach ($values as $offset => $value) {
			if (!legacy_array_arg($function, $position + $offset, $value)) {
				return false;
			}
		}
		return true;
	}
}

// phpcs:disable Drupal.Commenting.FunctionComment.Missing -- each helper stands for the php function it is named after
if (!function_exists('legacy_callback')) {
	/**
	 * Makes the caller's own callback callable from a helper.
	 *
	 * The rewrite puts a helper in front of an array function, and a helper cannot call the
	 * protected or private method its caller could.
	 */
	function legacy_callback(mixed $callback): mixed
	{
		if ($callback === null || is_callable($callback)) {
			return $callback;
		}
		// frame 2 is the method that called the helper
		$caller =
			debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 3)[2] ??
			[];
		if (!isset($caller['class'])) {
			return $callback;
		}
		return Closure::bind(
			static fn(callable|array|string $c): Closure => Closure::fromCallable($c),
			null,
			$caller['class'],
		)($callback);
	}
}

if (!function_exists('legacy_array_filter')) {
	function legacy_array_filter(mixed $array, mixed ...$args): ?array
	{
		if (isset($args[0])) {
			$args[0] = legacy_callback($args[0]);
		}
		return legacy_arrays('array_filter', 1, $array) ? array_filter($array, ...$args) : null;
	}
}

if (!function_exists('legacy_array_map')) {
	function legacy_array_map(mixed $callback, mixed ...$arrays): ?array
	{
		$callback = legacy_callback($callback);
		return legacy_arrays('array_map', 2, ...$arrays) ? array_map($callback, ...$arrays) : null;
	}
}

if (!function_exists('legacy_array_reduce')) {
	function legacy_array_reduce(mixed $array, mixed ...$args): mixed
	{
		if (isset($args[0])) {
			$args[0] = legacy_callback($args[0]);
		}
		return legacy_arrays('array_reduce', 1, $array) ? array_reduce($array, ...$args) : null;
	}
}

if (!function_exists('legacy_array_walk')) {
	function legacy_array_walk(mixed &$array, mixed ...$args): ?bool
	{
		if (isset($args[0])) {
			$args[0] = legacy_callback($args[0]);
		}
		return is_object($array) || legacy_arrays('array_walk', 1, $array)
			? array_walk($array, ...$args)
			: null;
	}
}

if (!function_exists('legacy_array_walk_recursive')) {
	function legacy_array_walk_recursive(mixed &$array, mixed ...$args): ?bool
	{
		if (isset($args[0])) {
			$args[0] = legacy_callback($args[0]);
		}
		return legacy_arrays('array_walk_recursive', 1, $array)
			? array_walk_recursive($array, ...$args)
			: null;
	}
}

if (!function_exists('legacy_array_diff')) {
	function legacy_array_diff(mixed $array, mixed ...$arrays): ?array
	{
		return legacy_arrays('array_diff', 1, $array, ...$arrays)
			? array_diff($array, ...$arrays)
			: null;
	}
}

if (!function_exists('legacy_array_diff_key')) {
	function legacy_array_diff_key(mixed $array, mixed ...$arrays): ?array
	{
		return legacy_arrays('array_diff_key', 1, $array, ...$arrays)
			? array_diff_key($array, ...$arrays)
			: null;
	}
}

if (!function_exists('legacy_array_diff_assoc')) {
	function legacy_array_diff_assoc(mixed $array, mixed ...$arrays): ?array
	{
		return legacy_arrays('array_diff_assoc', 1, $array, ...$arrays)
			? array_diff_assoc($array, ...$arrays)
			: null;
	}
}

if (!function_exists('legacy_array_intersect')) {
	function legacy_array_intersect(mixed $array, mixed ...$arrays): ?array
	{
		return legacy_arrays('array_intersect', 1, $array, ...$arrays)
			? array_intersect($array, ...$arrays)
			: null;
	}
}

if (!function_exists('legacy_array_intersect_key')) {
	function legacy_array_intersect_key(mixed $array, mixed ...$arrays): ?array
	{
		return legacy_arrays('array_intersect_key', 1, $array, ...$arrays)
			? array_intersect_key($array, ...$arrays)
			: null;
	}
}

if (!function_exists('legacy_array_unique')) {
	function legacy_array_unique(mixed $array, mixed ...$args): ?array
	{
		return legacy_arrays('array_unique', 1, $array) ? array_unique($array, ...$args) : null;
	}
}

if (!function_exists('legacy_array_slice')) {
	function legacy_array_slice(mixed $array, mixed ...$args): ?array
	{
		// php 7 took false from a failed array_search() as offset 0; this file is strict
		if (is_bool($args[0] ?? null)) {
			$args[0] = (int) $args[0];
		}
		return legacy_arrays('array_slice', 1, $array) ? array_slice($array, ...$args) : null;
	}
}

if (!function_exists('legacy_array_splice')) {
	function legacy_array_splice(mixed &$array, mixed ...$args): ?array
	{
		// php 7 took false from a failed array_search() as offset 0; this file is strict
		if (is_bool($args[0] ?? null)) {
			$args[0] = (int) $args[0];
		}
		return legacy_arrays('array_splice', 1, $array) ? array_splice($array, ...$args) : null;
	}
}

if (!function_exists('legacy_array_reverse')) {
	function legacy_array_reverse(mixed $array, mixed ...$args): ?array
	{
		return legacy_arrays('array_reverse', 1, $array) ? array_reverse($array, ...$args) : null;
	}
}

if (!function_exists('legacy_array_search')) {
	function legacy_array_search(
		mixed $needle,
		mixed $haystack,
		mixed ...$args,
	): int|string|false|null {
		return legacy_arrays('array_search', 2, $haystack)
			? array_search($needle, $haystack, ...$args)
			: null;
	}
}

if (!function_exists('legacy_array_flip')) {
	function legacy_array_flip(mixed $array): ?array
	{
		return legacy_arrays('array_flip', 1, $array) ? array_flip($array) : null;
	}
}

if (!function_exists('legacy_array_sum')) {
	function legacy_array_sum(mixed $array): int|float|null
	{
		return legacy_arrays('array_sum', 1, $array) ? array_sum($array) : null;
	}
}

if (!function_exists('legacy_array_product')) {
	function legacy_array_product(mixed $array): int|float|null
	{
		return legacy_arrays('array_product', 1, $array) ? array_product($array) : null;
	}
}

if (!function_exists('legacy_array_pop')) {
	function legacy_array_pop(mixed &$array): mixed
	{
		return legacy_arrays('array_pop', 1, $array) ? array_pop($array) : null;
	}
}

if (!function_exists('legacy_array_shift')) {
	function legacy_array_shift(mixed &$array): mixed
	{
		return legacy_arrays('array_shift', 1, $array) ? array_shift($array) : null;
	}
}

if (!function_exists('legacy_array_push')) {
	function legacy_array_push(mixed &$array, mixed ...$values): ?int
	{
		return legacy_arrays('array_push', 1, $array) ? array_push($array, ...$values) : null;
	}
}

if (!function_exists('legacy_array_unshift')) {
	function legacy_array_unshift(mixed &$array, mixed ...$values): ?int
	{
		return legacy_arrays('array_unshift', 1, $array) ? array_unshift($array, ...$values) : null;
	}
}

if (!function_exists('legacy_array_column')) {
	function legacy_array_column(mixed $array, mixed ...$args): ?array
	{
		return legacy_arrays('array_column', 1, $array) ? array_column($array, ...$args) : null;
	}
}

if (!function_exists('legacy_array_combine')) {
	function legacy_array_combine(mixed $keys, mixed $values): ?array
	{
		return legacy_arrays('array_combine', 1, $keys, $values)
			? array_combine($keys, $values)
			: null;
	}
}

if (!function_exists('legacy_array_fill_keys')) {
	function legacy_array_fill_keys(mixed $keys, mixed $value): ?array
	{
		return legacy_arrays('array_fill_keys', 1, $keys) ? array_fill_keys($keys, $value) : null;
	}
}

if (!function_exists('legacy_array_chunk')) {
	function legacy_array_chunk(mixed $array, mixed ...$args): ?array
	{
		return legacy_arrays('array_chunk', 1, $array) ? array_chunk($array, ...$args) : null;
	}
}

if (!function_exists('legacy_array_key_first')) {
	function legacy_array_key_first(mixed $array): int|string|null
	{
		return legacy_arrays('array_key_first', 1, $array) ? array_key_first($array) : null;
	}
}

if (!function_exists('legacy_array_key_last')) {
	function legacy_array_key_last(mixed $array): int|string|null
	{
		return legacy_arrays('array_key_last', 1, $array) ? array_key_last($array) : null;
	}
}

if (!function_exists('legacy_array_count_values')) {
	function legacy_array_count_values(mixed $array): ?array
	{
		return legacy_arrays('array_count_values', 1, $array) ? array_count_values($array) : null;
	}
}

if (!function_exists('legacy_array_pad')) {
	function legacy_array_pad(mixed $array, mixed ...$args): ?array
	{
		return legacy_arrays('array_pad', 1, $array) ? array_pad($array, ...$args) : null;
	}
}

if (!function_exists('legacy_array_rand')) {
	function legacy_array_rand(mixed $array, mixed ...$args): mixed
	{
		return legacy_arrays('array_rand', 1, $array) ? array_rand($array, ...$args) : null;
	}
}

if (!function_exists('legacy_array_replace')) {
	function legacy_array_replace(mixed $array, mixed ...$arrays): ?array
	{
		return legacy_arrays('array_replace', 1, $array, ...$arrays)
			? array_replace($array, ...$arrays)
			: null;
	}
}

if (!function_exists('legacy_array_replace_recursive')) {
	function legacy_array_replace_recursive(mixed $array, mixed ...$arrays): ?array
	{
		return legacy_arrays('array_replace_recursive', 1, $array, ...$arrays)
			? array_replace_recursive($array, ...$arrays)
			: null;
	}
}

if (!function_exists('legacy_array_merge_recursive')) {
	function legacy_array_merge_recursive(mixed ...$arrays): ?array
	{
		return legacy_arrays('array_merge_recursive', 1, ...$arrays)
			? array_merge_recursive(...$arrays)
			: null;
	}
}

if (!function_exists('legacy_array_is_list')) {
	function legacy_array_is_list(mixed $array): ?bool
	{
		return legacy_arrays('array_is_list', 1, $array) ? array_is_list($array) : null;
	}
}

if (!function_exists('legacy_shuffle')) {
	function legacy_shuffle(mixed &$array): ?bool
	{
		return legacy_arrays('shuffle', 1, $array) ? shuffle($array) : null;
	}
}

if (!function_exists('legacy_sort')) {
	function legacy_sort(mixed &$array, mixed ...$args): ?bool
	{
		return legacy_arrays('sort', 1, $array) ? sort($array, ...$args) : null;
	}
}

if (!function_exists('legacy_rsort')) {
	function legacy_rsort(mixed &$array, mixed ...$args): ?bool
	{
		return legacy_arrays('rsort', 1, $array) ? rsort($array, ...$args) : null;
	}
}

if (!function_exists('legacy_usort')) {
	function legacy_usort(mixed &$array, mixed ...$args): ?bool
	{
		if (isset($args[0])) {
			$args[0] = legacy_callback($args[0]);
		}
		return legacy_arrays('usort', 1, $array) ? usort($array, ...$args) : null;
	}
}

if (!function_exists('legacy_uasort')) {
	function legacy_uasort(mixed &$array, mixed ...$args): ?bool
	{
		if (isset($args[0])) {
			$args[0] = legacy_callback($args[0]);
		}
		return legacy_arrays('uasort', 1, $array) ? uasort($array, ...$args) : null;
	}
}

if (!function_exists('legacy_uksort')) {
	function legacy_uksort(mixed &$array, mixed ...$args): ?bool
	{
		if (isset($args[0])) {
			$args[0] = legacy_callback($args[0]);
		}
		return legacy_arrays('uksort', 1, $array) ? uksort($array, ...$args) : null;
	}
}

if (!function_exists('legacy_asort')) {
	function legacy_asort(mixed &$array, mixed ...$args): ?bool
	{
		return legacy_arrays('asort', 1, $array) ? asort($array, ...$args) : null;
	}
}

if (!function_exists('legacy_arsort')) {
	function legacy_arsort(mixed &$array, mixed ...$args): ?bool
	{
		return legacy_arrays('arsort', 1, $array) ? arsort($array, ...$args) : null;
	}
}

if (!function_exists('legacy_ksort')) {
	function legacy_ksort(mixed &$array, mixed ...$args): ?bool
	{
		return legacy_arrays('ksort', 1, $array) ? ksort($array, ...$args) : null;
	}
}

if (!function_exists('legacy_krsort')) {
	function legacy_krsort(mixed &$array, mixed ...$args): ?bool
	{
		return legacy_arrays('krsort', 1, $array) ? krsort($array, ...$args) : null;
	}
}

if (!function_exists('legacy_natsort')) {
	function legacy_natsort(mixed &$array): ?bool
	{
		return legacy_arrays('natsort', 1, $array) ? natsort($array) : null;
	}
}

if (!function_exists('legacy_natcasesort')) {
	function legacy_natcasesort(mixed &$array): ?bool
	{
		return legacy_arrays('natcasesort', 1, $array) ? natcasesort($array) : null;
	}
}

if (!function_exists('legacy_end')) {
	function legacy_end(mixed &$array): mixed
	{
		return legacy_arrays('end', 1, $array) ? end($array) : null;
	}
}

if (!function_exists('legacy_reset')) {
	function legacy_reset(mixed &$array): mixed
	{
		return legacy_arrays('reset', 1, $array) ? reset($array) : null;
	}
}

if (!function_exists('legacy_next')) {
	function legacy_next(mixed &$array): mixed
	{
		return legacy_arrays('next', 1, $array) ? next($array) : null;
	}
}

if (!function_exists('legacy_prev')) {
	function legacy_prev(mixed &$array): mixed
	{
		return legacy_arrays('prev', 1, $array) ? prev($array) : null;
	}
}

if (!function_exists('legacy_current')) {
	function legacy_current(mixed $array): mixed
	{
		if (is_object($array)) {
			return current((array) $array);
		}
		return legacy_arrays('current', 1, $array) ? current($array) : null;
	}
}

if (!function_exists('legacy_key')) {
	function legacy_key(mixed $array): int|string|null
	{
		if (is_object($array)) {
			return key((array) $array);
		}
		return legacy_arrays('key', 1, $array) ? key($array) : null;
	}
}

if (!function_exists('legacy_max')) {
	function legacy_max(mixed $value, mixed ...$values): mixed
	{
		if ($values === [] && !legacy_array_arg('max', 1, $value)) {
			return null;
		}
		return max($value, ...$values);
	}
}

if (!function_exists('legacy_min')) {
	function legacy_min(mixed $value, mixed ...$values): mixed
	{
		if ($values === [] && !legacy_array_arg('min', 1, $value)) {
			return null;
		}
		return min($value, ...$values);
	}
}

if (!function_exists('legacy_sizeof')) {
	function legacy_sizeof(mixed $value, int $mode = COUNT_NORMAL): int
	{
		return legacy_count($value, $mode);
	}
}
// phpcs:enable Drupal.Commenting.FunctionComment.Missing

if (!function_exists('legacy_create_function')) {
	/**
	 * Stands in for a create_function() call whose code is only known at run time, without eval.
	 *
	 * @throws Error
	 *   When the body is neither a gettext plural rule nor a literal put in front of the argument.
	 */
	function legacy_create_function(string $args, string $code): Closure
	{
		// polyfills load before any autoloader on some hosts
		require_once __DIR__ . '/RuntimeFunction.php';

		return RuntimeFunction::create($args, $code) ??
			throw new Error(
				'create_function() with code built at run time cannot run without eval',
			);
	}
}

if (!function_exists('legacy_number')) {
	/**
	 * Gives a value as PHP 7 compared it with a number.
	 *
	 * A string that is not numeric becomes its leading number, or 0.
	 */
	function legacy_number(mixed $value): mixed
	{
		return is_string($value) && !is_numeric($value) ? (float) $value : $value;
	}
}

if (!function_exists('legacy_like')) {
	/**
	 * Gives a value as PHP 7 compared it with a string that is not numeric.
	 *
	 * A number equal to the string's leading number, 0 for most, comes back as the string.
	 */
	function legacy_like(mixed $value, string $string): mixed
	{
		return (is_int($value) || is_float($value)) && $value == (float) $string ? $string : $value;
	}
}

if (!function_exists('legacy_needle')) {
	/**
	 * Gives a needle as PHP 7 searched for it: a number was the character with that code.
	 */
	function legacy_needle(mixed $needle): mixed
	{
		return is_int($needle) || is_float($needle) ? chr((int) $needle % 256) : $needle;
	}
}

if (!function_exists('legacy_strpos')) {
	/**
	 * Runs strpos() with a numeric needle read as PHP 7 did.
	 */
	function legacy_strpos(mixed $haystack, mixed $needle, mixed ...$args): mixed
	{
		return strpos((string) $haystack, (string) legacy_needle($needle), ...$args);
	}
}

if (!function_exists('legacy_stripos')) {
	/**
	 * Runs stripos() with a numeric needle read as PHP 7 did.
	 */
	function legacy_stripos(mixed $haystack, mixed $needle, mixed ...$args): mixed
	{
		return stripos((string) $haystack, (string) legacy_needle($needle), ...$args);
	}
}

if (!function_exists('legacy_strrpos')) {
	/**
	 * Runs strrpos() with a numeric needle read as PHP 7 did.
	 */
	function legacy_strrpos(mixed $haystack, mixed $needle, mixed ...$args): mixed
	{
		return strrpos((string) $haystack, (string) legacy_needle($needle), ...$args);
	}
}

if (!function_exists('legacy_strripos')) {
	/**
	 * Runs strripos() with a numeric needle read as PHP 7 did.
	 */
	function legacy_strripos(mixed $haystack, mixed $needle, mixed ...$args): mixed
	{
		return strripos((string) $haystack, (string) legacy_needle($needle), ...$args);
	}
}

if (!function_exists('legacy_strstr')) {
	/**
	 * Runs strstr() with a numeric needle read as PHP 7 did.
	 */
	function legacy_strstr(mixed $haystack, mixed $needle, mixed ...$args): mixed
	{
		return strstr((string) $haystack, (string) legacy_needle($needle), ...$args);
	}
}

if (!function_exists('legacy_stristr')) {
	/**
	 * Runs stristr() with a numeric needle read as PHP 7 did.
	 */
	function legacy_stristr(mixed $haystack, mixed $needle, mixed ...$args): mixed
	{
		return stristr((string) $haystack, (string) legacy_needle($needle), ...$args);
	}
}

if (!function_exists('legacy_strrchr')) {
	/**
	 * Runs strrchr() with a numeric needle read as PHP 7 did.
	 */
	function legacy_strrchr(mixed $haystack, mixed $needle, mixed ...$args): mixed
	{
		return strrchr((string) $haystack, (string) legacy_needle($needle), ...$args);
	}
}

if (!function_exists('legacy_htmlspecialchars')) {
	/**
	 * Runs htmlspecialchars() with the flags PHP 8.0 and older defaulted to, which leave a single quote alone.
	 */
	function legacy_htmlspecialchars(mixed $string, mixed $flags = null, mixed ...$args): string
	{
		return htmlspecialchars((string) $string, $flags ?? ENT_COMPAT | ENT_HTML401, ...$args);
	}
}

if (!function_exists('legacy_htmlentities')) {
	/**
	 * Runs htmlentities() with the flags PHP 8.0 and older defaulted to, which leave a single quote alone.
	 */
	function legacy_htmlentities(mixed $string, mixed $flags = null, mixed ...$args): string
	{
		return htmlentities((string) $string, $flags ?? ENT_COMPAT | ENT_HTML401, ...$args);
	}
}

if (!function_exists('legacy_htmlspecialchars_decode')) {
	/**
	 * Runs htmlspecialchars_decode() with the flags of PHP 8.0 and older.
	 *
	 * Those leave a single quote alone.
	 */
	function legacy_htmlspecialchars_decode(
		mixed $string,
		mixed $flags = null,
		mixed ...$args,
	): string {
		return htmlspecialchars_decode(
			(string) $string,
			$flags ?? ENT_COMPAT | ENT_HTML401,
			...$args,
		);
	}
}

if (!function_exists('legacy_html_entity_decode')) {
	/**
	 * Runs html_entity_decode() with the flags PHP 8.0 and older defaulted to, which leave a single quote alone.
	 */
	function legacy_html_entity_decode(mixed $string, mixed $flags = null, mixed ...$args): string
	{
		return html_entity_decode((string) $string, $flags ?? ENT_COMPAT | ENT_HTML401, ...$args);
	}
}

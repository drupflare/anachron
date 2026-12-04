<?php

/**
 * @file
 * Drupal 7 functions from includes/errors.
 */

declare(strict_types=1);

if (!function_exists('_drupal_get_last_caller')) {
	/**
	 * Picks the file, line and calling function from a backtrace, as Drupal 7's error handler did.
	 *
	 * @param array $backtrace
	 *   A debug_backtrace() result.
	 *
	 * @return array
	 *   The first frame with 'file', 'line' and a 'function' naming its caller.
	 */
	function _drupal_get_last_caller($backtrace)
	{
		$blacklist = ['debug', '_drupal_error_handler', '_drupal_exception_handler'];
		while (
			($backtrace && !isset($backtrace[0]['line'])) ||
			(isset($backtrace[1]['function']) && in_array($backtrace[1]['function'], $blacklist))
		) {
			array_shift($backtrace);
		}

		$call = $backtrace[0] ?? [];

		if (isset($backtrace[1])) {
			if (isset($backtrace[1]['class'])) {
				$call['function'] =
					$backtrace[1]['class'] .
					$backtrace[1]['type'] .
					$backtrace[1]['function'] .
					'()';
			} else {
				$call['function'] = $backtrace[1]['function'] . '()';
			}
		} else {
			$call['function'] = 'main()';
		}
		return $call;
	}
}

if (!function_exists('_drupal_decode_exception')) {
	/**
	 * Turns an exception into the placeholders of a log message, as Drupal 7's _drupal_decode_exception() did.
	 *
	 * @param \Throwable $exception
	 *   The exception.
	 *
	 * @return array
	 *   The %type, !message, %function, %file, %line and severity_level values.
	 */
	function _drupal_decode_exception($exception)
	{
		$message = $exception->getMessage();

		$backtrace = $exception->getTrace();
		array_unshift($backtrace, [
			'line' => $exception->getLine(),
			'file' => $exception->getFile(),
		]);

		if ($exception instanceof PDOException) {
			$dbFunctions = ['db_query', 'db_query_range'];
			while (
				isset($backtrace[1]) &&
				((isset($backtrace[1]['class']) &&
					(str_contains($backtrace[1]['class'], 'Query') ||
						str_contains($backtrace[1]['class'], 'Database') ||
						str_contains($backtrace[1]['class'], 'PDO'))) ||
					in_array($backtrace[1]['function'] ?? '', $dbFunctions))
			) {
				array_shift($backtrace);
			}
			if (isset($exception->query_string, $exception->args)) {
				$message .=
					': ' . $exception->query_string . '; ' . print_r($exception->args, true);
			}
		}
		$caller = _anachron_d7_last_caller($backtrace);

		return [
			'%type' => get_class($exception),
			'!message' => check_plain($message),
			'%function' => $caller['function'],
			'%file' => $caller['file'],
			'%line' => $caller['line'],
			'severity_level' => WATCHDOG_ERROR,
		];
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Joomla\CMS\Factory;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Input\Input;

/**
 * Joomla 3 JRequest over the input of the running Joomla 6 application.
 *
 * Filtering goes through the input's own filter. Mask bit 2 returns the value raw and bit 4 applies
 * the HTML filter.
 */
final class JRequest
{
	/**
	 * Reads one value from a request hash and filters it.
	 *
	 * @return mixed
	 *   The filtered value, or the default when the name is not set.
	 */
	public static function getVar(
		$name,
		$default = null,
		$hash = 'default',
		$type = 'none',
		$mask = 0,
	) {
		$mask = (int) $mask;
		$value = self::input($hash)->get($name, $default, self::filter($type, $mask));

		return is_string($value) && !($mask & 1) ? trim($value) : $value;
	}

	/**
	 * Reads an integer from a request hash.
	 *
	 * @return int
	 *   The value, cast to an integer.
	 */
	public static function getInt($name, $default = 0, $hash = 'default')
	{
		return self::getVar($name, $default, $hash, 'INT');
	}

	/**
	 * Reads an unsigned integer from a request hash.
	 *
	 * @return int
	 *   The value, cast to an unsigned integer.
	 */
	public static function getUint($name, $default = 0, $hash = 'default')
	{
		return self::getVar($name, $default, $hash, 'UINT');
	}

	/**
	 * Reads a float from a request hash.
	 *
	 * @return float
	 *   The value, cast to a float.
	 */
	public static function getFloat($name, $default = 0.0, $hash = 'default')
	{
		return self::getVar($name, $default, $hash, 'FLOAT');
	}

	/**
	 * Reads a boolean from a request hash.
	 *
	 * @return bool
	 *   The value, cast to a boolean.
	 */
	public static function getBool($name, $default = false, $hash = 'default')
	{
		return self::getVar($name, $default, $hash, 'BOOL');
	}

	/**
	 * Reads a word (letters and underscores) from a request hash.
	 *
	 * @return string
	 *   The filtered word.
	 */
	public static function getWord($name, $default = '', $hash = 'default')
	{
		return self::getVar($name, $default, $hash, 'WORD');
	}

	/**
	 * Reads a command string (letters, digits, underscores, periods, hyphens) from a request hash.
	 *
	 * @return string
	 *   The filtered command string.
	 */
	public static function getCmd($name, $default = '', $hash = 'default')
	{
		return self::getVar($name, $default, $hash, 'CMD');
	}

	/**
	 * Reads a string from a request hash.
	 *
	 * @return string
	 *   The filtered string.
	 */
	public static function getString($name, $default = '', $hash = 'default', $mask = 0)
	{
		return self::getVar($name, $default, $hash, 'STRING', $mask);
	}

	/**
	 * Sets one value on a request hash.
	 *
	 * @return mixed
	 *   The value the hash held before.
	 */
	public static function setVar($name, $value = null, $hash = 'method', $overwrite = true)
	{
		$input = self::input($hash);
		$previous = $input->get($name, null, 'raw');

		if ($overwrite || !$input->exists($name)) {
			$input->set($name, $value);
			// the hash input is a copy, and controllers read the application's own
			Factory::getApplication()->getInput()->set($name, $value);
			$GLOBALS['_' . self::source($hash)][$name] = $value;
			$_REQUEST[$name] = $value;
		}

		return $previous;
	}

	/**
	 * Returns every value in a request hash, filtered by the mask.
	 *
	 * @return array<string, mixed>
	 *   The filtered values, keyed by name.
	 */
	public static function get($hash = 'default', $mask = 0)
	{
		$names = array_keys($GLOBALS['_' . self::source($hash)] ?? []);

		// getArray() with no keys filters by the values, so an empty request must return early.
		if ($names === []) {
			return [];
		}

		$filter = self::filter('string', (int) $mask);

		return self::input($hash)->getArray(array_fill_keys($names, $filter));
	}

	/**
	 * Sets several values on a request hash.
	 *
	 * @return void
	 */
	public static function set($array, $hash = 'default', $overwrite = true)
	{
		foreach ($array as $key => $value) {
			self::setVar($key, $value, $hash, $overwrite);
		}
	}

	/**
	 * Checks the form token on a request hash.
	 *
	 * @return bool
	 *   True when the token matches.
	 */
	public static function checkToken($method = 'post')
	{
		if ($method === 'default') {
			$method = 'request';
		}

		return Session::checkToken($method);
	}

	/**
	 * Returns the request method in upper case.
	 *
	 * @return string
	 *   The method, such as GET or POST.
	 */
	public static function getMethod()
	{
		return Factory::getApplication()->getInput()->getMethod();
	}

	/**
	 * Maps a J3 filter type and mask to a J6 input filter name.
	 *
	 * @return string
	 *   The filter name the J6 input accepts.
	 */
	private static function filter(string $type, int $mask): string
	{
		if ($mask & 2) {
			return 'raw';
		}

		if ($mask & 4) {
			return 'html';
		}

		return $type;
	}

	/**
	 * Maps a J3 hash name to the superglobal it reads, upper case.
	 *
	 * @return string
	 *   The superglobal name without the leading underscore.
	 */
	private static function source(string $hash): string
	{
		$hash = strtoupper($hash);

		if ($hash === 'METHOD') {
			$hash = Factory::getApplication()->getInput()->getMethod();
		}

		return in_array($hash, ['GET', 'POST', 'FILES', 'COOKIE', 'ENV', 'SERVER'], true)
			? $hash
			: 'REQUEST';
	}

	/**
	 * Returns the input object for a request hash.
	 *
	 * @return Input
	 *   The input for the hash.
	 */
	private static function input(string $hash): Input
	{
		return Factory::getApplication()->getInput()->{strtolower(self::source($hash))};
	}

	/**
	 * Gives the path and query of the request.
	 */
	public static function getUri(): string
	{
		return Uri::getInstance()->toString(['path', 'query']);
	}
}

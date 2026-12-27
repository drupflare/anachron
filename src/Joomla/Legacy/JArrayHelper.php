<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Joomla\Utilities\ArrayHelper;

/**
 * Joomla 3 JArrayHelper over Joomla\Utilities\ArrayHelper.
 *
 * J3 changed its array argument in place for toInteger() and sortObjects(); the J6 helper returns
 * a new array, so those two write the result back. Every other method passes through.
 */
class JArrayHelper
{
	/**
	 * Converts an array's values to integers, in place.
	 *
	 * @return void
	 */
	public static function toInteger(&$array, $default = null)
	{
		$array = ArrayHelper::toInteger($array, $default);
	}

	/**
	 * Sorts an array of objects by one property, in place.
	 *
	 * @return void
	 */
	public static function sortObjects(
		&$a,
		$k,
		$direction = 1,
		$caseSensitive = true,
		$locale = false,
	) {
		$a = ArrayHelper::sortObjects($a, $k, $direction, $caseSensitive, $locale);
	}

	/**
	 * Passes a call through to the J6 helper.
	 *
	 * @return mixed
	 *   The helper's result.
	 */
	public static function __callStatic($name, $arguments)
	{
		return ArrayHelper::{$name}(...$arguments);
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Joomla\Database\ParameterType;

/**
 * The binding methods a Joomla 4 or 5 query class declared it had.
 */
interface PreparableInterface
{
	/**
	 * Binds a variable to a named parameter.
	 */
	public function bind(
		$key,
		&$value,
		$dataType = ParameterType::STRING,
		$length = 0,
		$driverOptions = [],
	);

	/**
	 * Removes a bound parameter.
	 */
	public function unbind($key);

	/**
	 * Gives the bound parameters, or one of them.
	 */
	public function &getBounded($key = null);
}

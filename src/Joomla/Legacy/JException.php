<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Exception;

/**
 * Joomla 3 JException: an exception that carries a level, extra info and a backtrace flag.
 *
 * The J3 error-list methods (getError(), getErrors(), toString()) are not ported.
 */
class JException extends Exception
{
	/**
	 * The J3 properties, keyed by name.
	 *
	 * @var array<string, mixed>
	 */
	private array $properties;

	/**
	 * Creates the exception.
	 */
	public function __construct($msg, $code = 0, $level = null, $info = null, $backtrace = false)
	{
		parent::__construct((string) $msg, (int) $code);

		$this->properties = ['level' => $level, 'info' => $info, 'backtrace' => $backtrace];
	}

	/**
	 * Returns one J3 property.
	 *
	 * @return mixed
	 *   The property value, or the default when it is not set.
	 */
	public function get($property, $default = null)
	{
		return $this->properties[$property] ?? $default;
	}

	/**
	 * Sets one J3 property.
	 *
	 * @return void
	 */
	public function set($property, $value = null)
	{
		$this->properties[$property] = $value;
	}
}

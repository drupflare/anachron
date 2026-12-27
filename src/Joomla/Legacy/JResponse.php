<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Joomla\CMS\Factory;

/**
 * Joomla 3 JResponse over the application's web response.
 *
 * Joomla 6 keeps one body string, where J3 kept named segments. getBody(true) returns that string
 * as the only element, which matches J3 only for a body set as a single segment.
 */
final class JResponse
{
	/**
	 * Sets or reads whether the response may be cached.
	 *
	 * @return mixed
	 *   The current setting.
	 */
	public static function allowCache($allow = null)
	{
		return self::app()->allowCache($allow);
	}

	/**
	 * Sets a response header.
	 *
	 * @return void
	 */
	public static function setHeader($name, $value, $replace = false)
	{
		self::app()->setHeader($name, $value, $replace);
	}

	/**
	 * Returns the response headers.
	 *
	 * @return array<int, array<string, string>>
	 *   The headers, each with its name and value.
	 */
	public static function getHeaders()
	{
		return self::app()->getHeaders();
	}

	/**
	 * Removes every response header.
	 *
	 * @return void
	 */
	public static function clearHeaders()
	{
		self::app()->clearHeaders();
	}

	/**
	 * Sends the response headers.
	 *
	 * @return void
	 */
	public static function sendHeaders()
	{
		self::app()->sendHeaders();
	}

	/**
	 * Replaces the response body.
	 *
	 * @return void
	 */
	public static function setBody($content)
	{
		self::app()->setBody($content);
	}

	/**
	 * Adds content before the response body.
	 *
	 * @return void
	 */
	public static function prependBody($content)
	{
		self::app()->prependBody($content);
	}

	/**
	 * Adds content after the response body.
	 *
	 * @return void
	 */
	public static function appendBody($content)
	{
		self::app()->appendBody($content);
	}

	/**
	 * Returns the response body.
	 *
	 * @return string|list<string>
	 *   The body, or the body as a one-element list when $toArray is set.
	 */
	public static function getBody($toArray = false)
	{
		$body = self::app()->getBody();

		return $toArray ? [$body] : $body;
	}

	/**
	 * Returns the response as a string.
	 *
	 * @return string
	 *   The response text.
	 */
	public static function toString($compress = false)
	{
		return self::app()->toString($compress);
	}

	/**
	 * Returns the running application.
	 */
	private static function app(): object
	{
		return Factory::getApplication();
	}
}

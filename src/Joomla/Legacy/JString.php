<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Joomla\String\Normalise;
use Joomla\String\StringHelper;
use Joomla\Uri\UriHelper;

/**
 * Joomla 3 JString: the Joomla\String\StringHelper helpers plus the two J3 methods that moved.
 */
abstract class JString extends StringHelper
{
	/**
	 * Splits a camel-case string into its words.
	 *
	 * @return list<string>
	 *   The words.
	 */
	public static function splitCamelCase($string)
	{
		return Normalise::fromCamelCase($string, true);
	}

	/**
	 * Parses a URL the way the J3 method did.
	 *
	 * @return array<string, mixed>|false
	 *   The URL parts, or false when the URL cannot be parsed.
	 */
	// phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps -- the J3 method name
	public static function parse_url($url)
	{
		return UriHelper::parse_url($url);
	}
}

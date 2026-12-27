<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Joomla\CMS\Application\ApplicationHelper;
use Joomla\CMS\Application\CMSApplication;

/**
 * The static helpers of Joomla 3's JApplication.
 */
final class JApplication
{
	/**
	 * Makes a string safe for a URL.
	 */
	public static function stringURLSafe(string $string, string $language = ''): string
	{
		return ApplicationHelper::stringURLSafe($string, $language);
	}

	/**
	 * Hashes a seed with the site's secret.
	 */
	public static function getHash(string $seed): string
	{
		return ApplicationHelper::getHash($seed);
	}

	/**
	 * Gives the application of a client.
	 */
	public static function getInstance(string $client): object
	{
		return CMSApplication::getInstance($client);
	}
}

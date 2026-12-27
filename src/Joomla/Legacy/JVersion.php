<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Joomla\CMS\Version;

/**
 * The version Joomla 3 code asks for under the name JVersion: the last Joomla 3 release.
 *
 * Installers gate on it and refuse anything newer than they were written for. anachron supplies
 * the behavior they expect, so the answer is the release they understand. Code that asks under the
 * current name, Joomla\CMS\Version, is told the truth.
 */
class JVersion
{
	public const PRODUCT = 'Joomla!';

	public const RELEASE = '3.10';

	public const DEV_LEVEL = '12';

	// joomla 3 declared these as properties, which scripts read off an instance
	public string $PRODUCT = self::PRODUCT;

	public string $RELEASE = self::RELEASE;

	public string $DEV_LEVEL = self::DEV_LEVEL;

	/**
	 * The release and patch level.
	 */
	public function getShortVersion(): string
	{
		return self::RELEASE . '.' . self::DEV_LEVEL;
	}

	/**
	 * The product and version as one line.
	 */
	public function getLongVersion(): string
	{
		return self::PRODUCT . ' ' . $this->getShortVersion() . ' Stable';
	}

	/**
	 * Tells whether the reported release is at least a given one.
	 *
	 * @param string $minimum
	 *   The release an extension needs.
	 */
	public function isCompatible($minimum): bool
	{
		return version_compare($this->getShortVersion(), (string) $minimum, 'ge');
	}

	/**
	 * Passes anything else to the running Joomla's version object.
	 *
	 * @param string $name
	 *   The method name.
	 * @param array $arguments
	 *   Its arguments.
	 *
	 * @return mixed
	 *   What the running Joomla returns.
	 */
	public function __call(string $name, array $arguments)
	{
		return (new Version())->$name(...$arguments);
	}
}

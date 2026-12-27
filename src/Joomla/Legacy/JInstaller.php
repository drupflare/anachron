<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\Installer;
use Joomla\Database\DatabaseInterface;

/**
 * The installer under its Joomla 3 name, with the database `new JInstaller` expects it to have.
 *
 * Joomla 6 injects the database only through Installer::getInstance(). A type hint on JInstaller
 * would refuse an installer core built itself.
 */
class JInstaller extends Installer
{
	/**
	 * Builds an installer and hands it the site database.
	 *
	 * @param mixed ...$arguments
	 *   The arguments of Joomla\CMS\Installer\Installer.
	 */
	public function __construct(...$arguments)
	{
		parent::__construct(...$arguments);
		$this->setDatabase(Factory::getContainer()->get(DatabaseInterface::class));
	}
}

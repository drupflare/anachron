<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Joomla\Archive\Archive;
use Joomla\CMS\Factory;

/**
 * Joomla 3 JArchive over the archive package Joomla 6 ships.
 */
final class JArchive
{
	/**
	 * Unpacks an archive into a folder.
	 */
	public static function extract(string $archive, string $folder): bool
	{
		$tmp = Factory::getApplication()->get('tmp_path') ?: sys_get_temp_dir();

		return (new Archive(['tmp_path' => $tmp]))->extract($archive, $folder);
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Joomla\Database\DatabaseInterface;
use UnexpectedValueException;

/**
 * The model database trait Joomla 4 and 5 shipped under Joomla\CMS\MVC\Model.
 */
trait DatabaseAwareTrait
{
	/**
	 * The database, under the name extensions read it by.
	 *
	 * @var \Joomla\Database\DatabaseInterface|null
	 */
	protected $_db;

	/**
	 * Gives the database set on the object.
	 */
	public function getDbo()
	{
		return $this->_db ?:
			throw new UnexpectedValueException('Database driver not set in ' . __CLASS__);
	}

	/**
	 * Sets the database.
	 */
	public function setDbo(?DatabaseInterface $db = null)
	{
		$this->_db = $db;
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

/**
 * The limit methods a Joomla 4 or 5 query class declared it had.
 */
interface LimitableInterface
{
	/**
	 * Adds a limit to a query string.
	 */
	public function processLimit($query, $limit, $offset = 0);

	/**
	 * Sets the limit and offset.
	 */
	public function setLimit($limit = 0, $offset = 0);
}

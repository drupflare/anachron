<?php

/**
 * @file
 * Drupal 7 functions from modules/statistics.
 */

declare(strict_types=1);

if (!function_exists('statistics_get')) {
	/**
	 * Returns the view counters of a node, as Drupal 7's statistics_get() did.
	 *
	 * Reads the node_counter table that the statistics module keeps.
	 *
	 * @param int $nid
	 *   The node id. Zero and negative ids return null.
	 *
	 * @return array|false|null
	 *   The totalcount, daycount and timestamp of the node, false when it has no counter row, or null.
	 */
	function statistics_get($nid)
	{
		if ($nid > 0) {
			$database = \Drupal::database();
			if (!$database->schema()->tableExists('node_counter')) {
				return false;
			}
			return $database
				->select('node_counter', 'nc')
				->fields('nc', ['totalcount', 'daycount', 'timestamp'])
				->condition('nid', $nid)
				->execute()
				->fetchAssoc();
		}
		return null;
	}
}

<?php

/**
 * @file
 * Drupal 7 functions from includes/file.mimetypes.
 */

declare(strict_types=1);

use Drupflare\Anachron\Drupal\File\D7MimeData;

if (!function_exists('file_mimetype_mapping')) {
	/**
	 * Returns the MIME mapping, with modules' alterations, as Drupal 7's function did.
	 *
	 * @return array{mimetypes: array<int, string>, extensions: array<string, int>}
	 *   The mimetypes by id, and the id each extension maps to.
	 */
	function file_mimetype_mapping()
	{
		static $mapping = null;
		if ($mapping === null) {
			$mapping = file_default_mimetype_mapping();
			\Drupal::moduleHandler()->alter('file_mimetype_mapping', $mapping);
		}
		return $mapping;
	}
}

if (!function_exists('file_default_mimetype_mapping')) {
	/**
	 * Returns Drupal 7's default MIME mapping, as its file.mimetypes.inc did.
	 *
	 * @return array{mimetypes: array<int, string>, extensions: array<string, int>}
	 *   The mapping, in Drupal 7's shape.
	 */
	function file_default_mimetype_mapping()
	{
		return D7MimeData::mapping();
	}
}

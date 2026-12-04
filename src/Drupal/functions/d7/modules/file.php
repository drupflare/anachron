<?php

/**
 * @file
 * Drupal 7 functions from modules/file.
 */

declare(strict_types=1);

use Drupflare\Anachron\Drupal\File\D7MimeData;

if (!function_exists('file_icon_map')) {
	/**
	 * Returns the generic icon name for a MIME type, as Drupal 7's file_icon_map() did.
	 *
	 * @param object $file
	 *   A file object with filemime.
	 *
	 * @return string|false
	 *   The icon name, or false when the type has no generic icon.
	 */
	function file_icon_map($file)
	{
		return D7MimeData::iconMap()[$file->filemime] ?? false;
	}
}

if (!function_exists('file_icon_path')) {
	/**
	 * Returns the path of the icon for a file, as Drupal 7's file_icon_path() did.
	 *
	 * The lookup order is the same. Drupal 11 ships no PNG icon set, so the default directory
	 * holds none and the function returns false until file_icon_directory points at one.
	 *
	 * @param object $file
	 *   A file object with filemime.
	 * @param string|null $icon_directory
	 *   The directory to search, or null for the setting or the file module's icons.
	 *
	 * @return string|false
	 *   The icon path, or false when no icon is found.
	 */
	function file_icon_path($file, $icon_directory = null)
	{
		$icon_directory ??= variable_get(
			'file_icon_directory',
			\Drupal::service('extension.list.module')->getPath('file') . '/icons',
		);

		$dashed_mime = strtr($file->filemime, ['/' => '-']);
		$icon_path = $icon_directory . '/' . $dashed_mime . '.png';
		if (file_exists($icon_path)) {
			return $icon_path;
		}

		$generic_mime = (string) file_icon_map($file);
		$icon_path = $icon_directory . '/' . $generic_mime . '.png';
		if ($generic_mime && file_exists($icon_path)) {
			return $icon_path;
		}

		foreach (['audio', 'image', 'text', 'video'] as $category) {
			if (strpos($file->filemime, $category . '/') === 0) {
				$icon_path = $icon_directory . '/' . $category . '-x-generic.png';
				if (file_exists($icon_path)) {
					return $icon_path;
				}
			}
		}

		$icon_path = $icon_directory . '/application-octet-stream.png';
		if (file_exists($icon_path)) {
			return $icon_path;
		}
		return false;
	}
}

if (!function_exists('file_field_widget_uri')) {
	/**
	 * Returns the upload directory URI for a file field instance, as Drupal 7's function did.
	 *
	 * @param array<string, mixed> $field
	 *   The field array with settings.uri_scheme.
	 * @param array<string, mixed> $instance
	 *   The instance array with settings.file_directory.
	 * @param array<string, mixed> $data
	 *   Token data for token_replace().
	 *
	 * @return string
	 *   The URI, such as public://images.
	 */
	function file_field_widget_uri($field, $instance, $data = [])
	{
		$destination = trim($instance['settings']['file_directory'], '/');
		$destination = token_replace($destination, $data);
		return $field['settings']['uri_scheme'] . '://' . $destination;
	}
}

if (!function_exists('_file_generic_settings_max_filesize')) {
	/**
	 * Validates the maximum upload size field, as Drupal 7's element validator did.
	 */
	function _file_generic_settings_max_filesize($element, &$form_state)
	{
		if (!empty($element['#value']) && !is_numeric(parse_size($element['#value']))) {
			form_error(
				$element,
				(string) t(
					'The "!name" option must contain a valid value. You may either leave the text field empty or enter a string like "512" (bytes), "80 KB" (kilobytes) or "50 MB" (megabytes).',
					['!name' => t($element['title'])],
				),
			);
		}
	}
}

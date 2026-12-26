<?php

/**
 * @file
 * Drupal 7 functions from includes/file.
 */

declare(strict_types=1);

use Drupal\Component\Utility\Unicode;
use Drupal\Core\File\Exception\FileException;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;

if (!function_exists('drupal_basename')) {
	/**
	 * Returns the file name of a path or URI, as Drupal 7's drupal_basename() did.
	 *
	 * Trailing separators are removed first, so a directory path returns its last segment.
	 *
	 * @param string $uri
	 *   The path or URI.
	 * @param string|null $suffix
	 *   A suffix to strip from the result.
	 *
	 * @return string
	 *   The file name.
	 */
	function drupal_basename($uri, $suffix = null)
	{
		$separators = '/';
		if (DIRECTORY_SEPARATOR !== '/') {
			$separators .= DIRECTORY_SEPARATOR;
		}
		$uri = rtrim($uri, $separators);
		$filename = preg_match('@[^' . preg_quote($separators, '@') . ']+$@', $uri, $matches)
			? $matches[0]
			: '';
		if ($suffix) {
			$filename = preg_replace('@' . preg_quote($suffix, '@') . '$@', '', $filename);
		}
		return $filename;
	}
}

if (!function_exists('drupal_dirname')) {
	/**
	 * Returns the directory part of a path or URI, as Drupal 7's drupal_dirname() did.
	 *
	 * @param string $uri
	 *   The path or URI.
	 *
	 * @return string
	 *   The directory name.
	 */
	function drupal_dirname($uri)
	{
		return Drupal::service('file_system')->dirname($uri);
	}
}

if (!function_exists('drupal_tempnam')) {
	/**
	 * Creates a temporary file in a stream wrapper directory, as Drupal 7's drupal_tempnam() did.
	 *
	 * @param string $directory
	 *   A directory, usually a stream wrapper URI such as public://.
	 * @param string $prefix
	 *   The file name prefix.
	 *
	 * @return string|false
	 *   The URI of the new file, or false on failure.
	 */
	function drupal_tempnam($directory, $prefix)
	{
		return Drupal::service('file_system')->tempnam($directory, $prefix);
	}
}

if (!function_exists('file_uri_scheme')) {
	/**
	 * Returns the scheme of a stream URI, as Drupal 7's file_uri_scheme() did.
	 *
	 * @param string $uri
	 *   A stream, referenced as "scheme://target".
	 *
	 * @return string|false
	 *   The scheme, or false when the URI has none.
	 */
	function file_uri_scheme($uri)
	{
		$uri = (string) $uri;
		$position = strpos($uri, '://');
		return $position ? substr($uri, 0, $position) : false;
	}
}

if (!function_exists('file_default_scheme')) {
	/**
	 * Returns the default stream scheme, as Drupal 7's file_default_scheme() did.
	 *
	 * @return string
	 *   'public', 'private' or another scheme set as the default.
	 */
	function file_default_scheme()
	{
		return \Drupal::config('system.file')->get('default_scheme');
	}
}

if (!function_exists('file_stream_wrapper_uri_normalize')) {
	/**
	 * Normalizes a stream URI, as Drupal 7's file_stream_wrapper_uri_normalize() did.
	 *
	 * Trims slashes from the target when the scheme has a registered wrapper. Other URIs
	 * are returned unchanged.
	 *
	 * @param string $uri
	 *   The URI to normalize.
	 *
	 * @return string
	 *   The normalized URI.
	 */
	function file_stream_wrapper_uri_normalize($uri)
	{
		$scheme = file_uri_scheme($uri);
		if ($scheme && \Drupal::service('stream_wrapper_manager')->isValidScheme($scheme)) {
			$target = trim(substr($uri, strpos($uri, '://') + 3), '\/');
			$uri = $scheme . '://' . $target;
		}
		return $uri;
	}
}

if (!function_exists('file_valid_uri')) {
	/**
	 * Checks that a URI has a scheme with a registered wrapper, as Drupal 7's did.
	 *
	 * @param string $uri
	 *   The URI to test. A bare path is not valid.
	 *
	 * @return bool
	 *   True if the URI is allowed.
	 */
	function file_valid_uri($uri)
	{
		$scheme = file_uri_scheme($uri);
		return !empty($scheme) &&
			\Drupal::service('stream_wrapper_manager')->isValidScheme($scheme);
	}
}

if (!function_exists('file_stream_wrapper_get_instance_by_uri')) {
	/**
	 * Returns a stream wrapper for a URI, as Drupal 7's function did.
	 *
	 * @param string $uri
	 *   A stream, referenced as "scheme://target".
	 *
	 * @return StreamWrapperInterface|false
	 *   A wrapper with the URI set, or false when no wrapper handles the scheme.
	 */
	function file_stream_wrapper_get_instance_by_uri($uri)
	{
		return \Drupal::service('stream_wrapper_manager')->getViaUri($uri) ?? false;
	}
}

if (!function_exists('file_build_uri')) {
	/**
	 * Builds a URI in the default files scheme, as Drupal 7's file_build_uri() did.
	 *
	 * @param string $path
	 *   The path relative to the scheme root.
	 *
	 * @return string
	 *   The normalized URI.
	 */
	function file_build_uri($path)
	{
		return file_stream_wrapper_uri_normalize(file_default_scheme() . '://' . $path);
	}
}

if (!function_exists('file_load_multiple')) {
	/**
	 * Loads managed files as file objects, as Drupal 7's file_load_multiple() did.
	 *
	 * With both, the fids filter the rows the conditions match. Empty fids with no
	 * conditions loads every file.
	 *
	 * @param int[] $fids
	 *   File ids to load, or an empty array for all of them.
	 * @param array<string, mixed> $conditions
	 *   Property values the files must have.
	 *
	 * @return object[]
	 *   The file objects, keyed by fid.
	 */
	function file_load_multiple($fids = [], $conditions = [])
	{
		$storage = \Drupal::entityTypeManager()->getStorage('file');
		if ($conditions === []) {
			$files = $storage->loadMultiple($fids ?: null);
		} else {
			$files = $storage->loadByProperties($conditions);
			if ($fids) {
				$files = array_intersect_key($files, array_flip($fids));
			}
		}
		return array_map(_file_d7_object(...), $files);
	}
}

if (!function_exists('file_save')) {
	/**
	 * Saves a managed file, as Drupal 7's file_save() did, through the File entity.
	 *
	 * A Drupal 7 style object is written to its entity and gets its fid, size and timestamp
	 * back. A File entity is saved as it is.
	 *
	 * @param FileInterface|object $file
	 *   The file entity, or an object with uri, filename, filemime, uid and status.
	 *
	 * @return FileInterface|object
	 *   The saved file.
	 */
	function file_save($file)
	{
		$file = LegacyEntity::unwrap($file);
		if ($file instanceof FileInterface) {
			$file->setSize(filesize($file->getFileUri()));
			$file->save();
			return $file;
		}
		$entity = empty($file->fid) ? null : File::load($file->fid);
		$entity ??= File::create();
		foreach (['uid', 'uri', 'filename', 'filemime', 'status'] as $field) {
			if (property_exists($file, $field)) {
				$entity->set($field, $file->$field);
			}
		}
		$entity->setSize(filesize($entity->getFileUri()));
		$entity->save();
		$file->fid = $entity->id();
		$file->filesize = $entity->getSize();
		$file->timestamp = \Drupal::time()->getRequestTime();
		return $file;
	}
}

if (!function_exists('file_usage_list')) {
	/**
	 * Lists where a file is used, as Drupal 7's file_usage_list() did.
	 *
	 * @param object $file
	 *   A file object with a fid.
	 *
	 * @return array<string, array<string, array<int|string, int>>>
	 *   Usage counts keyed by module, entity type and id.
	 */
	function file_usage_list($file)
	{
		$result = \Drupal::database()
			->select('file_usage', 'f')
			->fields('f', ['module', 'type', 'id', 'count'])
			->condition('fid', $file->fid)
			->condition('count', 0, '>')
			->execute();
		$references = [];
		foreach ($result as $usage) {
			$references[$usage->module][$usage->type][$usage->id] = $usage->count;
		}
		return $references;
	}
}

if (!function_exists('file_usage_add')) {
	/**
	 * Records that a module uses a file, as Drupal 7's file_usage_add() did.
	 *
	 * A file object with no fid fails the same way it did on Drupal 7: file_usage.fid is not null.
	 *
	 * @param object $file
	 *   A file object with a fid.
	 * @param string $module
	 *   The module using the file.
	 * @param string $type
	 *   The entity type of the object holding the file.
	 * @param int|string $id
	 *   The id of that object.
	 * @param int $count
	 *   The number of references to add.
	 */
	function file_usage_add($file, $module, $type, $id, $count = 1)
	{
		\Drupal::database()
			->merge('file_usage')
			->keys(['fid' => $file->fid, 'module' => $module, 'type' => $type, 'id' => $id])
			->fields(['count' => $count])
			->expression('count', 'count + :count', [':count' => $count])
			->execute();
	}
}

if (!function_exists('file_usage_delete')) {
	/**
	 * Removes file usage records, as Drupal 7's file_usage_delete() did.
	 *
	 * @param object $file
	 *   A file object with a fid.
	 * @param string $module
	 *   The module whose usage to remove.
	 * @param string|null $type
	 *   The entity type, or null for every type.
	 * @param int|string|null $id
	 *   The entity id, or null for every id.
	 * @param int $count
	 *   The number of references to remove. Zero removes all of them.
	 */
	function file_usage_delete($file, $module, $type = null, $id = null, $count = 1)
	{
		$db = \Drupal::database();
		$query = $db
			->delete('file_usage')
			->condition('module', $module)
			->condition('fid', $file->fid);
		if ($type && $id) {
			$query->condition('type', $type)->condition('id', $id);
		}
		if ($count) {
			$query->condition('count', $count, '<=');
		}
		$result = $query->execute();

		if (!$result && $count > 0) {
			$query = $db
				->update('file_usage')
				->condition('module', $module)
				->condition('fid', $file->fid);
			if ($type && $id) {
				$query->condition('type', $type)->condition('id', $id);
			}
			$query->expression('count', 'count - :count', [':count' => $count]);
			$query->execute();
		}
	}
}

if (!function_exists('file_delete')) {
	/**
	 * Deletes a file from disk and its records, as Drupal 7's file_delete() did.
	 *
	 * @param object $file
	 *   A file object with uri and fid.
	 * @param bool $force
	 *   Delete even when modules still record usage of the file.
	 *
	 * @return bool|array<string, array<string, array<int|string, int>>>
	 *   True on success, false on failure, or the usage list when the file is still in use.
	 */
	function file_delete($file, $force = false)
	{
		if (!file_valid_uri($file->uri)) {
			\Drupal::logger('file')->error(
				'File %file could not be deleted because it is not a valid URI.',
				['%file' => $file->uri],
			);
			\Drupal::messenger()->addError(
				t(
					'The specified file %file could not be deleted, because it is not a valid URI. More information is available in the system log.',
					['%file' => $file->uri],
				),
			);
			return false;
		}
		if (!$force && ($references = file_usage_list($file))) {
			return $references;
		}
		$entity = _file_d7_entity($file);
		if ($entity !== null) {
			$uri = $entity->getFileUri();
			$entity->delete();
			return !file_exists($uri);
		}
		\Drupal::moduleHandler()->invokeAll('file_delete', [$file]);
		if (!file_unmanaged_delete($file->uri)) {
			return false;
		}
		\Drupal::database()->delete('file_usage')->condition('fid', $file->fid)->execute();
		return true;
	}
}

if (!function_exists('file_move')) {
	/**
	 * Moves a file and updates its record, as Drupal 7's file_move() did.
	 *
	 * @param object $file
	 *   A file object with uri, filename and fid.
	 * @param string $destination
	 *   The destination URI. It must use a registered scheme.
	 * @param int $replace
	 *   The FILE_EXISTS_* value.
	 *
	 * @return object|false
	 *   The moved file object, or false on failure.
	 */
	function file_move($file, $destination = null, $replace = FILE_EXISTS_RENAME)
	{
		if (!file_valid_uri($destination)) {
			\Drupal::logger('file')->error(
				'File %file could not be moved, because the destination %destination is invalid.',
				['%file' => $file->uri, '%destination' => $destination],
			);
			\Drupal::messenger()->addError(
				t(
					'The specified file %file could not be moved, because the destination is invalid. More information is available in the system log.',
					['%file' => $file->uri],
				),
			);
			return false;
		}
		$uri = file_unmanaged_move($file->uri, $destination, $replace);
		if ($uri === false) {
			return false;
		}

		$delete_source = false;
		$moved = clone $file;
		$moved->uri = $uri;
		if ($replace == FILE_EXISTS_REPLACE) {
			$existing_files = file_load_multiple([], ['uri' => $uri]);
			if (count($existing_files)) {
				$existing = reset($existing_files);
				$delete_source = true;
				$moved->fid = $existing->fid;
			}
		} elseif ($replace == FILE_EXISTS_RENAME && is_file($destination)) {
			$moved->filename = basename($destination);
		}

		$moved = file_save($moved);
		\Drupal::moduleHandler()->invokeAll('file_move', [
			_file_d7_entity($moved) ?? $moved,
			_file_d7_entity($file) ?? $file,
		]);
		if ($delete_source) {
			file_delete($file);
		}
		return $moved;
	}
}

if (!function_exists('file_destination')) {
	/**
	 * Works out the destination path for a file, as Drupal 7's file_destination() did.
	 *
	 * @param string $destination
	 *   The desired URI or path.
	 * @param int $replace
	 *   The FILE_EXISTS_* value.
	 *
	 * @return string|false
	 *   The destination, or false when it exists and the mode is error.
	 *
	 * @throws RuntimeException
	 *   When the file name is not valid UTF-8.
	 */
	function file_destination($destination, $replace)
	{
		$basename = basename($destination);
		if (!Unicode::validateUtf8($basename)) {
			throw new RuntimeException(sprintf("Invalid filename '%s'", $basename));
		}
		if ($replace == FILE_EXISTS_ERROR && file_exists($destination)) {
			return false;
		}
		return \Drupal::service('file_system')->getDestinationFilename(
			$destination,
			_file_d7_exists_mode($replace),
		);
	}
}

if (!function_exists('file_unmanaged_copy')) {
	/**
	 * Copies a file without a database record, as Drupal 7's file_unmanaged_copy() did.
	 *
	 * @param string $source
	 *   The path or URI of the source file.
	 * @param string|null $destination
	 *   The destination URI, or null for the default files scheme.
	 * @param int $replace
	 *   The FILE_EXISTS_* value.
	 *
	 * @return string|false
	 *   The destination path, or false on failure.
	 */
	function file_unmanaged_copy($source, $destination = null, $replace = FILE_EXISTS_RENAME)
	{
		$destination ??= file_build_uri(basename($source));
		try {
			return \Drupal::service('file_system')->copy(
				$source,
				$destination,
				_file_d7_exists_mode($replace),
			);
		} catch (FileException $e) {
			\Drupal::logger('file')->error($e->getMessage());
			\Drupal::messenger()->addError(
				t('The specified file %file could not be copied.', ['%file' => $source]),
			);
			return false;
		}
	}
}

if (!function_exists('file_unmanaged_move')) {
	/**
	 * Moves a file without a database record, as Drupal 7's file_unmanaged_move() did.
	 *
	 * It copies the file, then deletes the source.
	 *
	 * @param string $source
	 *   The path or URI of the source file.
	 * @param string|null $destination
	 *   The destination URI, or null for the default files scheme.
	 * @param int $replace
	 *   The FILE_EXISTS_* value.
	 *
	 * @return string|false
	 *   The new path, or false on failure.
	 */
	function file_unmanaged_move($source, $destination = null, $replace = FILE_EXISTS_RENAME)
	{
		$filepath = file_unmanaged_copy($source, $destination, $replace);
		if ($filepath === false || file_unmanaged_delete($source) === false) {
			return false;
		}
		return $filepath;
	}
}

if (!function_exists('file_unmanaged_delete')) {
	/**
	 * Deletes a file or a missing path, as Drupal 7's file_unmanaged_delete() did.
	 *
	 * A directory is refused. A path that does not exist counts as deleted.
	 *
	 * @param string $path
	 *   The path or URI to delete.
	 *
	 * @return bool
	 *   True on success or when nothing is there, false otherwise.
	 */
	function file_unmanaged_delete($path)
	{
		if (is_dir($path)) {
			\Drupal::logger('file')->error(
				'%path is a directory and cannot be removed using file_unmanaged_delete().',
				['%path' => $path],
			);
			return false;
		}
		if (is_file($path)) {
			return unlink($path);
		}
		if (!file_exists($path)) {
			\Drupal::logger('file')->notice(
				'The file %path was not deleted, because it does not exist.',
				['%path' => $path],
			);
			return true;
		}
		\Drupal::logger('file')->error(
			'The file %path is not of a recognized type so it was not deleted.',
			['%path' => $path],
		);
		return false;
	}
}

if (!function_exists('file_unmanaged_delete_recursive')) {
	/**
	 * Deletes a path and everything under it, as Drupal 7's function did.
	 *
	 * @param string $path
	 *   A path or URI, to a file or a directory.
	 *
	 * @return bool
	 *   True on success or when nothing is there, false otherwise.
	 */
	function file_unmanaged_delete_recursive($path)
	{
		if (is_dir($path)) {
			$dir = dir($path);
			while (($entry = $dir->read()) !== false) {
				if ($entry == '.' || $entry == '..') {
					continue;
				}
				file_unmanaged_delete_recursive($path . '/' . $entry);
			}
			$dir->close();
			return rmdir($path);
		}
		return file_unmanaged_delete($path);
	}
}

if (!function_exists('file_unmanaged_save_data')) {
	/**
	 * Writes data to a file without a database record, as Drupal 7's function did.
	 *
	 * @param string $data
	 *   The contents to write.
	 * @param string|null $destination
	 *   The destination URI, or null for the default files scheme.
	 * @param int $replace
	 *   The FILE_EXISTS_* value.
	 *
	 * @return string|false
	 *   The path of the new file, or false on failure.
	 */
	function file_unmanaged_save_data($data, $destination = null, $replace = FILE_EXISTS_RENAME)
	{
		$temp_name = \Drupal::service('file_system')->tempnam('temporary://', 'file');
		if ($temp_name === false || file_put_contents($temp_name, $data) === false) {
			\Drupal::messenger()->addError(t('The file could not be created.'));
			return false;
		}
		return file_unmanaged_move($temp_name, $destination, $replace);
	}
}

if (!function_exists('file_get_mimetype')) {
	/**
	 * Determines the MIME type of a file from its extensions, as Drupal 7's function did.
	 *
	 * Tries the shortest suffix first, so my.awesome.image.jpeg checks jpeg, then image.jpeg,
	 * then awesome.image.jpeg, as Drupal 7 did.
	 *
	 * @param string $uri
	 *   A URI, path or file name.
	 * @param array<string, mixed>|null $mapping
	 *   A mapping of the same shape as file_mimetype_mapping(), or null for the default.
	 *
	 * @return string
	 *   The MIME type, or application/octet-stream when no extension matches.
	 */
	function file_get_mimetype($uri, $mapping = null)
	{
		$wrapper = file_stream_wrapper_get_instance_by_uri($uri);
		if ($wrapper && method_exists($wrapper, 'getMimeType')) {
			return $wrapper->getMimeType($uri, $mapping);
		}
		$mapping ??= file_mimetype_mapping();
		$extension = '';
		$file_parts = explode('.', basename((string) $uri));
		array_shift($file_parts);
		while ($additional_part = array_pop($file_parts)) {
			$extension = strtolower($additional_part . ($extension ? '.' . $extension : ''));
			if (isset($mapping['extensions'][$extension])) {
				return $mapping['mimetypes'][$mapping['extensions'][$extension]];
			}
		}
		return 'application/octet-stream';
	}
}

if (!function_exists('file_upload_max_size')) {
	/**
	 * Returns the largest upload the server allows, as Drupal 7's file_upload_max_size() did.
	 *
	 * The smaller of post_max_size and a non-zero upload_max_filesize.
	 *
	 * @return float
	 *   The limit in bytes.
	 */
	function file_upload_max_size()
	{
		$max_size = parse_size(ini_get('post_max_size'));
		$upload_max = parse_size(ini_get('upload_max_filesize'));
		return $upload_max > 0 && $upload_max < $max_size ? $upload_max : $max_size;
	}
}

if (!function_exists('file_directory_temp')) {
	/**
	 * Returns the temporary directory, as Drupal 7's file_directory_temp() did.
	 *
	 * The directory comes from the file_temp_path setting, then the operating system.
	 *
	 * @return string
	 *   The temporary directory.
	 */
	function file_directory_temp()
	{
		return \Drupal::service('file_system')->getTempDirectory();
	}
}

if (!function_exists('file_transfer')) {
	/**
	 * Streams a file to the client and ends the request, as Drupal 7's file_transfer() did.
	 *
	 * Headers go out with header(), because the request ends here and no response is built.
	 * drupal_exit() runs hook_exit and saves the session, as Drupal 7 did.
	 *
	 * @param string $uri
	 *   The URI to send.
	 * @param array<string, string> $headers
	 *   The headers to send.
	 */
	function file_transfer($uri, $headers)
	{
		if (ob_get_level()) {
			ob_end_clean();
		}
		foreach ($headers as $name => $value) {
			header($name . ': ' . $value);
		}
		$scheme = file_uri_scheme($uri);
		if (
			$scheme &&
			\Drupal::service('stream_wrapper_manager')->isValidScheme($scheme) &&
			($fd = fopen($uri, 'rb'))
		) {
			while (!feof($fd)) {
				echo fread($fd, 1024);
			}
			fclose($fd);
		} else {
			drupal_not_found();
		}
		drupal_exit();
	}
}

if (!function_exists('drupal_mkdir')) {
	/**
	 * Creates a directory, as Drupal 7's drupal_mkdir() did.
	 *
	 * @param string $uri
	 *   The directory to create.
	 * @param int|null $mode
	 *   The permissions, or null for file_chmod_directory.
	 * @param bool $recursive
	 *   Whether to create parent directories.
	 * @param resource|null $context
	 *   An optional stream context.
	 *
	 * @return bool
	 *   True on success.
	 */
	function drupal_mkdir($uri, $mode = null, $recursive = false, $context = null)
	{
		if ($mode === null) {
			$mode = variable_get('file_chmod_directory', 0775);
		}

		if ($context === null) {
			return mkdir($uri, $mode, $recursive);
		}
		return mkdir($uri, $mode, $recursive, $context);
	}
}

if (!function_exists('drupal_chmod')) {
	/**
	 * Changes the mode of a file or stream, as Drupal 7's drupal_chmod() did.
	 *
	 * @param string $uri
	 *   The file path or stream URI.
	 * @param int|null $mode
	 *   The mode. Null uses the file_chmod_directory or file_chmod_file setting.
	 *
	 * @return bool
	 *   True on success.
	 */
	function drupal_chmod($uri, $mode = null)
	{
		return \Drupal::service('file_system')->chmod($uri, $mode);
	}
}

if (!function_exists('drupal_rmdir')) {
	/**
	 * Removes an empty directory, as Drupal 7's drupal_rmdir() did.
	 *
	 * @param string $uri
	 *   The directory path or stream URI.
	 *
	 * @return bool
	 *   True on success.
	 */
	function drupal_rmdir($uri)
	{
		return \Drupal::service('file_system')->rmdir($uri);
	}
}

if (!function_exists('file_stream_wrapper_valid_scheme')) {
	/**
	 * Reports whether a scheme has a registered stream wrapper class, as Drupal 7's function did.
	 */
	function file_stream_wrapper_valid_scheme($scheme)
	{
		$class = \Drupal::service('stream_wrapper_manager')->getClass($scheme);
		return $class !== false && class_exists($class);
	}
}

if (!function_exists('file_stream_wrapper_get_instance_by_scheme')) {
	/**
	 * Returns a stream wrapper for a scheme with its URI set to scheme://, as Drupal 7's function did.
	 *
	 * @return \Drupal\Core\StreamWrapper\StreamWrapperInterface|false
	 *   The wrapper, or false when no handler is registered for the scheme.
	 */
	function file_stream_wrapper_get_instance_by_scheme($scheme)
	{
		$manager = \Drupal::service('stream_wrapper_manager');
		if ($manager->getClass($scheme) === false) {
			return false;
		}
		return $manager->getViaScheme($scheme);
	}
}

if (!function_exists('file_ensure_htaccess')) {
	/**
	 * Writes the .htaccess files for the protected file directories, as Drupal 7's function did.
	 *
	 * Drupal 11's htaccess writer covers the private and temporary directories and the config
	 * sync directory. It writes nothing into public://, which Drupal 11 leaves open. The writer
	 * also skips everything when auto_create_htaccess is off in settings.php.
	 */
	function file_ensure_htaccess()
	{
		\Drupal::service('file.htaccess_writer')->ensure();
	}
}

if (!function_exists('file_space_used')) {
	/**
	 * Returns the bytes used by managed files, as Drupal 7's file_space_used() did.
	 *
	 * @param int|null $uid
	 *   A user id, or null for every user.
	 * @param int $status
	 *   The file status to count. Permanent files by default.
	 *
	 * @return int|string|null
	 *   The sum of file sizes, or null when no file matches.
	 */
	function file_space_used($uid = null, $status = 1)
	{
		$query = \Drupal::database()->select('file_managed', 'f');
		$query->condition('f.status', $status);
		$query->addExpression('SUM(f.filesize)', 'filesize');
		if (isset($uid)) {
			$query->condition('f.uid', $uid);
		}
		return $query->execute()->fetchField();
	}
}

if (!function_exists('file_validate')) {
	/**
	 * Runs the validator callbacks and the file_validate hooks, as Drupal 7's file_validate() did.
	 *
	 * @param object $file
	 *   The file object. Passed by reference, as in Drupal 7.
	 * @param array<string, array<int, mixed>> $validators
	 *   Callback names mapped to the extra arguments each takes after the file.
	 *
	 * @return array<int, mixed>
	 *   The error messages. Empty when the file passes.
	 */
	function file_validate(object &$file, $validators = [])
	{
		$errors = [];
		foreach ($validators as $function => $args) {
			if (!function_exists($function)) {
				$errors[] = t('The file could not be validated, so it was rejected.');
				continue;
			}
			array_unshift($args, $file);
			$errors = array_merge($errors, call_user_func_array($function, $args));
		}
		$errors = array_merge(
			$errors,
			\Drupal::moduleHandler()->invokeAll('file_validate', [$file]),
		);
		if (
			empty($errors) &&
			!variable_get('allow_insecure_uploads', 0) &&
			preg_match('/\.(php|phar|pl|py|cgi|asp|js)(\.|$)/i', $file->filename)
		) {
			$errors[] = t('For security reasons, your upload has been rejected.');
		}
		return $errors;
	}
}

if (!function_exists('file_validate_size')) {
	/**
	 * Checks that a file is within the size limits, as Drupal 7's file_validate_size() did.
	 *
	 * @return array<int, mixed>
	 *   The error messages. Empty when the file passes.
	 */
	function file_validate_size(object $file, $file_limit = 0, $user_limit = 0)
	{
		$errors = [];
		if ($file_limit && $file->filesize > $file_limit) {
			$errors[] = t('The file is %filesize exceeding the maximum file size of %maxsize.', [
				'%filesize' => format_size($file->filesize),
				'%maxsize' => format_size($file_limit),
			]);
		}
		if ($user_limit) {
			$uid = \Drupal::currentUser()->id();
			if (file_space_used($uid) + $file->filesize > $user_limit) {
				$errors[] = t(
					'The file is %filesize which would exceed your disk quota of %quota.',
					[
						'%filesize' => format_size($file->filesize),
						'%quota' => format_size($user_limit),
					],
				);
			}
		}
		return $errors;
	}
}

if (!function_exists('file_validate_name_length')) {
	/**
	 * Checks that a file name is not empty and fits the database column, as Drupal 7 did.
	 *
	 * @return array<int, mixed>
	 *   The error messages. Empty when the file passes.
	 */
	function file_validate_name_length(object $file)
	{
		$errors = [];
		if (!isset($file->filename) || $file->filename === '') {
			$errors[] = t("The file's name is empty. Please give a name to the file.");
		}
		if (strlen($file->filename ?? '') > 240) {
			$errors[] = t(
				"The file's name exceeds the 240 characters limit. Please rename the file and try again.",
			);
		}
		return $errors;
	}
}

if (!function_exists('file_validate_is_image')) {
	/**
	 * Checks that a file is an image the image toolkit can read, as Drupal 7 did.
	 *
	 * @return array<int, mixed>
	 *   The error messages. Empty when the file passes.
	 */
	function file_validate_is_image(object $file)
	{
		$errors = [];
		$image = \Drupal::service('image.factory')->get($file->uri);
		if (!$image->isValid()) {
			$errors[] = t('Only JPEG, PNG and GIF images are allowed.');
		}
		return $errors;
	}
}

if (!function_exists('file_validate_image_resolution')) {
	/**
	 * Checks an image against a maximum and minimum resolution, scaling it down when allowed.
	 *
	 * @return array<int, mixed>
	 *   The error messages. Empty when the file passes.
	 */
	function file_validate_image_resolution(
		object $file,
		$maximum_dimensions = 0,
		$minimum_dimensions = 0,
	) {
		$errors = [];
		$image = \Drupal::service('image.factory')->get($file->uri);
		if (!$image->isValid()) {
			return $errors;
		}
		if ($maximum_dimensions) {
			[$width, $height] = array_map('intval', explode('x', $maximum_dimensions));
			if ($image->getWidth() > $width || $image->getHeight() > $height) {
				if ($image->scale($width, $height) && $image->save()) {
					$file->filesize = $image->getFileSize();
					$errors = [];
					\Drupal::messenger()->addStatus(
						t(
							'The image was resized to fit within the maximum allowed dimensions of %dimensions pixels.',
							[
								'%dimensions' => $maximum_dimensions,
							],
						),
					);
				} else {
					$errors[] = t(
						'The image exceeds the maximum allowed dimensions and an attempt to resize it failed.',
					);
				}
			}
		}
		if ($minimum_dimensions) {
			[$width, $height] = array_map('intval', explode('x', $minimum_dimensions));
			if ($image->getWidth() < $width || $image->getHeight() < $height) {
				$errors[] = t(
					'The image is too small; the minimum dimensions are %dimensions pixels.',
					[
						'%dimensions' => $minimum_dimensions,
					],
				);
			}
		}
		return $errors;
	}
}

if (!function_exists('file_copy')) {
	/**
	 * Copies a file and records the copy as a managed file, as Drupal 7's file_copy() did.
	 *
	 * @param object $source
	 *   The source file object, with a uri.
	 * @param string|null $destination
	 *   The destination URI. Null keeps the source's directory.
	 * @param int $replace
	 *   The FILE_EXISTS_* behavior for an existing destination.
	 *
	 * @return object|false
	 *   The new file object, or false on failure.
	 */
	function file_copy(object $source, $destination = null, $replace = FILE_EXISTS_RENAME)
	{
		if (!file_valid_uri($destination)) {
			\Drupal::logger('file')->error(
				'File %file could not be copied, because the destination %destination is invalid.',
				['%file' => $source->uri, '%destination' => $destination],
			);
			drupal_set_message(
				t(
					'The specified file %file could not be copied, because the destination is invalid. More information is available in the system log.',
					['%file' => $source->uri],
				),
				'error',
			);
			return false;
		}
		if ($uri = file_unmanaged_copy($source->uri, $destination, $replace)) {
			$file = clone $source;
			$file->fid = null;
			$file->uri = $uri;
			$file->filename = drupal_basename($uri);
			if ($replace == FILE_EXISTS_REPLACE) {
				$existing_files = file_load_multiple([], ['uri' => $uri]);
				if (count($existing_files)) {
					$existing = reset($existing_files);
					$file->fid = $existing->fid;
					$file->filename = $existing->filename;
				}
			} elseif ($replace == FILE_EXISTS_RENAME && is_file($destination)) {
				$file->filename = drupal_basename($destination);
			}
			$file = file_save($file);
			\Drupal::moduleHandler()->invokeAll('file_copy', [$file, $source]);
			return $file;
		}
		return false;
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\File;

use Drupal\Core\File\FileExists;
use Drupal\file\FileInterface;

/**
 * The upload service Drupal 11.5 added, for an older core.
 *
 * It takes the name Drupal\file\Upload\FormFileUploader only where core has no class of that name.
 * Drupal 11.5 turned file_save_upload() into a call to this service, so on an older core the
 * function still holds the behavior.
 */
class FormFileUploader
{
	/**
	 * Saves the files uploaded in one form field.
	 *
	 * @param string $formFieldName
	 *   The key of the upload element.
	 * @param array $validators
	 *   The file validation constraints.
	 * @param string $destination
	 *   The stream wrapper URI to copy to.
	 * @param int|null $delta
	 *   The single file to return, or null for all of them.
	 * @param \Drupal\Core\File\FileExists $fileExists
	 *   What to do when the destination exists.
	 *
	 * @return array|\Drupal\file\FileInterface|null|false
	 *   The file or files, false for a failed one, null when nothing was uploaded.
	 */
	public function saveFormUploadedFiles(
		string $formFieldName,
		array $validators = [],
		string $destination = 'temporary://',
		?int $delta = null,
		FileExists $fileExists = FileExists::Rename,
	): array|FileInterface|null|false {
		return file_save_upload($formFieldName, $validators, $destination, $delta, $fileExists);
	}
}

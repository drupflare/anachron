<?php

declare(strict_types=1);

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;

function drupal_realpath(string $uri): string|false
{
	$service = \Drupal::service('file_system');
	return !empty($uri) && $service instanceof FileSystemInterface
		? $service->realpath($uri)
		: false;
}

/**
 * @return array<string, array{name: string, class: string, description: string, type: int}>
 */
function file_get_stream_wrappers(int $filter = StreamWrapperInterface::ALL): array
{
	$service = \Drupal::service('stream_wrapper_manager');
	assert($service instanceof StreamWrapperManagerInterface);
	$wrappers = $service->getWrappers($filter);
	foreach ($wrappers as &$info) {
		$instance = new ($info['class'])();
		$info += ['name' => $instance->getName(), 'description' => $instance->getDescription()];
	}
	return $wrappers;
}

function file_prepare_directory(
	string &$directory,
	?int $options = FileSystemInterface::MODIFY_PERMISSIONS,
): bool {
	return \Drupal::service('file_system')->prepareDirectory($directory, $options);
}

/**
 * @param mixed[] $options
 *
 * @return object[]
 */
function file_scan_directory(string $dir, string $mask, array $options = []): array
{
	$files = [];
	if (is_dir($dir)) {
		$files = \Drupal::service('file_system')->scanDirectory($dir, $mask, $options);
	}
	return $files;
}

function file_uri_target(string $uri): string|bool
{
	$service = \Drupal::service('stream_wrapper_manager');
	assert($service instanceof StreamWrapperManagerInterface);
	return $service->getTarget($uri);
}

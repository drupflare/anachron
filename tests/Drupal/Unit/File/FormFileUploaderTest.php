<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\File;

use Drupal\Core\File\FileExists;
use Drupflare\Anachron\Drupal\File\FormFileUploader;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class FormFileUploaderTest extends TestCase
{
	#[RunInSeparateProcess]
	public function testEveryArgumentReachesFileSaveUpload(): void
	{
		// file.module is not loaded here, so its function is free to stand in for
		eval('function file_save_upload(...$arguments) { return $arguments; }');
		$uploader = new FormFileUploader();

		self::assertSame(
			['source_file', [], 'temporary://', null, FileExists::Rename],
			$uploader->saveFormUploadedFiles('source_file'),
		);
		self::assertSame(
			['csv', ['FileExtension' => []], 'private://in', 0, FileExists::Replace],
			$uploader->saveFormUploadedFiles(
				'csv',
				['FileExtension' => []],
				'private://in',
				0,
				FileExists::Replace,
			),
		);
	}

	public function testTheCoreNameResolvesToItOnlyBelow115(): void
	{
		if (version_compare(\Drupal::VERSION, '11.5', '>=')) {
			self::assertStringEndsWith(
				'/modules/file/src/Upload/FormFileUploader.php',
				(string) (new \ReflectionClass(
					'Drupal\file\Upload\FormFileUploader',
				))->getFileName(),
			);
			return;
		}

		self::assertInstanceOf(FormFileUploader::class, new \Drupal\file\Upload\FormFileUploader());
	}
}

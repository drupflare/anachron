<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;

final class FileModuleTest extends TestCase
{
	/**
	 * @var string[]
	 */
	private array $paths = [];

	private string $tempRoot = '';

	protected function tearDown(): void
	{
		$this->tearDownFile();
		$this->tearDownTailFile();
	}

	public function testIconMapReturnsFalseForUnmappedTypes(): void
	{
		$this->assertFalse(file_icon_map((object) ['filemime' => 'x-no/such-type']));
	}

	public function testIconPathFallsBackToTheCategoryIcon(): void
	{
		$dir = $this->tmpDir();
		$icon = $dir . '/image-x-generic.png';
		file_put_contents($icon, 'png');
		$this->paths[] = $icon;

		$this->assertSame($icon, file_icon_path((object) ['filemime' => 'image/x-unknown'], $dir));
		$this->assertFalse(file_icon_path((object) ['filemime' => 'video/x-unknown'], $dir));
	}

	public function testFileFieldWidgetUriReplacesTokensInTheDirectory(): void
	{
		$token = $this->createMock(\Drupal\Core\Utility\Token::class);
		$token
			->method('replace')
			->willReturnCallback(
				static fn(string $text): string => str_replace('[user]', 'bob', $text),
			);
		$this->services(['token' => $token]);
		$uri = file_field_widget_uri(
			['settings' => ['uri_scheme' => 'public']],
			['settings' => ['file_directory' => '/avatars/[user]/']],
			[],
		);
		$this->assertSame('public://avatars/bob', $uri);
	}

	public function testMaxFilesizeValidatorAcceptsEverySizeParseSizeReturnsAsNumeric(): void
	{
		$this->services([]);
		$before = count((array) form_get_errors());
		foreach (['512', '80 KB', 'lots'] as $value) {
			$element = [
				'#value' => $value,
				'#parents' => ['max'],
				'title' => 'Maximum upload size',
			];
			$state = [];
			_file_generic_settings_max_filesize($element, $state);
		}
		$this->assertSame($before, count((array) form_get_errors()));
	}

	protected function tearDownFile(): void
	{
		foreach (array_reverse($this->paths) as $path) {
			is_dir($path) ? rmdir($path) : @unlink($path);
		}
	}

	private function tmpDir(): string
	{
		$path = sys_get_temp_dir() . '/' . uniqid('d7dir', true);
		mkdir($path);
		$this->paths[] = $path;
		return $path;
	}

	protected function tearDownTailFile(): void
	{
		if ($this->tempRoot !== '') {
			@unlink($this->tempRoot . '/config/install/image.style.anachron_tail.yml');
			@rmdir($this->tempRoot . '/config/install');
			@rmdir($this->tempRoot . '/config');
			@rmdir($this->tempRoot);
		}
	}

	public function testUploadValidatorsCapTheSizeAtTheSmallerInstanceLimit(): void
	{
		$validators = file_field_widget_upload_validators(
			[],
			[
				'settings' => ['max_filesize' => '1024', 'file_extensions' => 'png jpg'],
			],
		);
		$this->assertSame([1024.0], $validators['file_validate_size']);
		$this->assertSame(['png jpg'], $validators['file_validate_extensions']);
	}

	public function testFileDescriptionFallsBackToTheFileName(): void
	{
		$this->assertSame(
			'Logo',
			_file_field_get_description_from_element([
				'#default_value' => ['description' => 'Logo', 'filename' => 'logo.png'],
			]),
		);
		$this->assertSame(
			'logo.png',
			_file_field_get_description_from_element([
				'#default_value' => ['filename' => 'logo.png'],
			]),
		);
		$this->assertFalse(_file_field_get_description_from_element(['#default_value' => []]));
	}

	public function testFileWidgetHelpersRecordARefusalAndReturnNoWidget(): void
	{
		CompatibilityRecord::reset();
		$form_state = [];
		$element = ['#type' => 'managed_file'];
		$this->assertSame($element, file_managed_file_process($element, $form_state, []));
		$this->assertSame($element, file_field_widget_process($element, $form_state, []));
		$this->assertSame([], file_field_widget_settings_form([], []));
		file_field_widget_submit([], $form_state);
		$this->assertSame(
			[
				'file_managed_file_process()',
				'file_field_widget_process()',
				'file_field_widget_settings_form()',
				'file_field_widget_submit()',
			],
			array_column(CompatibilityRecord::all(), 'shim'),
		);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function services(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
		$services['string_translation'] ??= $this->translation();
		$services['entity_type.repository'] ??= $this->entityTypeRepository();
		$container = $this->createMock(ContainerInterface::class);
		$container
			->method('has')
			->willReturnCallback(static fn(string $id): bool => isset($services[$id]));
		$container
			->method('get')
			->willReturnCallback(
				static fn(string $id): object => $services[$id] ??
					throw new \LogicException('No service ' . $id),
			);
		\Drupal::setContainer($container);
	}

	private function entityTypeRepository(): EntityTypeRepositoryInterface
	{
		$types = [
			'Drupal\image\Entity\ImageStyle' => 'image_style',
			'Drupal\field\Entity\FieldStorageConfig' => 'field_storage_config',
			'Drupflare\Anachron\Drupal\Entity\Role' => 'user_role',
			'Drupal\file\Entity\File' => 'file',
		];
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository
			->method('getEntityTypeFromClass')
			->willReturnCallback(static fn(string $class): string => $types[$class] ?? 'node');
		return $repository;
	}

	private function translation(): TranslationInterface
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translate')
			->willReturnCallback(
				static fn(string $string, array $args = [], array $options = []): string => strtr(
					$string,
					$args,
				),
			);
		return $translation;
	}
}

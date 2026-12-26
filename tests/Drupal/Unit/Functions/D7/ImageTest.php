<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal\Core\Image\ImageInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ImageTest extends TestCase
{
	/**
	 * @var string[]
	 */
	private array $paths = [];

	protected function tearDown(): void
	{
		foreach (array_reverse($this->paths) as $path) {
			is_dir($path) ? rmdir($path) : @unlink($path);
		}
	}

	public function testImageInfoReadsAPng(): void
	{
		$path = $this->tmpFile(
			base64_decode(
				'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=',
			),
		);

		$info = image_get_info($path);

		$this->assertSame(1, $info['width']);
		$this->assertSame('png', $info['extension']);
		$this->assertSame('image/png', $info['mime_type']);
		$this->assertGreaterThan(0, $info['file_size']);
	}

	public function testImageLoadReturnsFalseForAMissingFile(): void
	{
		$this->assertFalse(image_load('/no/such/image.png', 'gd'));
	}

	public function testImageResizeRoundsToWholePixels(): void
	{
		$resource = $this->imageResource();
		$resource->expects($this->once())->method('resize')->with(10, 21)->willReturn(true);

		$this->assertTrue(image_resize($this->imageObject(20, 40, $resource), 10.4, 20.6));
	}

	public function testImageCropWorksOutAMissingHeightFromTheAspectRatio(): void
	{
		$resource = $this->imageResource();
		$resource->expects($this->once())->method('crop')->with(0, 0, 50, 100)->willReturn(true);

		$this->assertTrue(image_crop($this->imageObject(200, 100, $resource), 0, 0, 50, 0));
	}

	public function testImageDimensionsScaleRefusesAnUpscaleWithoutPermission(): void
	{
		$dimensions = ['width' => 200, 'height' => 100];

		$this->assertFalse(image_dimensions_scale($dimensions, 300, null, false));
		$this->assertSame(['width' => 200, 'height' => 100], $dimensions);
	}

	public function testImageScaleKeepsTheAspectRatio(): void
	{
		$resource = $this->imageResource();
		$resource->expects($this->once())->method('resize')->with(100, 50)->willReturn(true);

		$this->assertTrue(image_scale($this->imageObject(200, 100, $resource), 100));
	}

	public function testImageScaleDoesNotUpscaleByDefault(): void
	{
		$resource = $this->imageResource();
		$resource->expects($this->never())->method('resize');

		$this->assertTrue(image_scale($this->imageObject(200, 100, $resource), 300));
	}

	private function tmpFile(string $contents = ''): string
	{
		$path = tempnam(sys_get_temp_dir(), 'd7file');
		file_put_contents($path, $contents);
		$this->paths[] = $path;
		return $path;
	}

	public function testAGdScratchImageIsTransparentForAPngAndWhiteOtherwise(): void
	{
		$png = image_gd_create_tmp((object) ['info' => ['extension' => 'png']], 3, 2);
		$jpeg = image_gd_create_tmp((object) ['info' => ['extension' => 'jpg']], 3, 2);

		$this->assertSame([3, 2], [imagesx($png), imagesy($png)]);
		$this->assertSame(127, imagecolorsforindex($png, imagecolorat($png, 0, 0))['alpha']);
		$this->assertSame(0xffffff, imagecolorat($jpeg, 0, 0));
	}

	private function imageObject(int $width, int $height, ImageInterface $resource): object
	{
		return (object) [
			'source' => 'image.png',
			'toolkit' => 'gd',
			'info' => ['width' => $width, 'height' => $height, 'mime_type' => 'image/png'],
			'resource' => $resource,
		];
	}

	private function imageResource(): ImageInterface&MockObject
	{
		$resource = $this->createMock(ImageInterface::class);
		$resource->method('getWidth')->willReturn(1);
		$resource->method('getHeight')->willReturn(1);
		return $resource;
	}
}

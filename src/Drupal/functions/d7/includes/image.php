<?php

/**
 * @file
 * Drupal 7 functions from includes/image.
 */

declare(strict_types=1);

use Drupal\system\Plugin\ImageToolkit\GDToolkit;

if (!function_exists('image_get_info')) {
	/**
	 * Reads the size and type of an image file, as Drupal 7's image_get_info() did.
	 *
	 * Reads with getimagesize(), the call Drupal 7's GD toolkit made. The $toolkit argument
	 * is kept for callers and ignored.
	 *
	 * @param string $filepath
	 *   The path or URI of the image.
	 * @param string|false $toolkit
	 *   Ignored.
	 *
	 * @return array<string, int|string>|false
	 *   The width, height, extension, mime_type and file_size, or false when the file is not an
	 *   image.
	 */
	function image_get_info($filepath, $toolkit = false)
	{
		if (!is_file($filepath) && !is_uploaded_file($filepath)) {
			return false;
		}
		$data = @getimagesize($filepath);
		if (!is_array($data)) {
			return false;
		}
		$extensions = [1 => 'gif', 2 => 'jpg', 3 => 'png'];
		return [
			'width' => $data[0],
			'height' => $data[1],
			'extension' => $extensions[$data[2]] ?? '',
			'mime_type' => $data['mime'],
			'file_size' => filesize($filepath),
		];
	}
}

if (!function_exists('image_get_toolkit')) {
	/**
	 * Returns the image toolkit id, as Drupal 7's image_get_toolkit() did.
	 *
	 * @return string|false
	 *   The toolkit id, or false when none is available.
	 */
	function image_get_toolkit()
	{
		return \Drupal::service('image.toolkit.manager')->getDefaultToolkitId() ?: false;
	}
}

if (!function_exists('image_load')) {
	/**
	 * Loads an image for editing, as Drupal 7's image_load() did.
	 *
	 * The image is a stdClass with source, info, toolkit and resource. resource is the
	 * Drupal 11 Image object the operations run on.
	 *
	 * @param string $file
	 *   The path or URI of the image.
	 * @param string|false $toolkit
	 *   The toolkit id, or false for the default.
	 *
	 * @return object|false
	 *   The image, or false when the file is not an image.
	 */
	function image_load($file, $toolkit = false)
	{
		$toolkit = $toolkit ?: image_get_toolkit();
		if (!$toolkit) {
			return false;
		}
		$info = image_get_info($file, $toolkit);
		if (!is_array($info)) {
			return false;
		}
		$handle = \Drupal::service('image.factory')->get($file, $toolkit);
		if (!$handle->isValid()) {
			return false;
		}
		$image = (object) [
			'source' => $file,
			'info' => $info,
			'toolkit' => $toolkit,
			'resource' => $handle,
		];
		// drupal 7 gd code draws on the resource itself; the image object stays for the operations
		if ($handle->getToolkit() instanceof GDToolkit) {
			$image->resource = $handle->getToolkit()->getImage();
			$image->handle = $handle;
		}
		return $image;
	}
}

if (!function_exists('image_gd_create_tmp')) {
	/**
	 * Creates a blank truecolor image, transparent for a PNG or GIF source, as Drupal 7 did.
	 *
	 * @param object $image
	 *   The source image, whose extension picks the background.
	 * @param int $width
	 *   The width.
	 * @param int $height
	 *   The height.
	 */
	function image_gd_create_tmp($image, $width, $height): \GdImage
	{
		$blank = imagecreatetruecolor((int) $width, (int) $height);
		if (in_array($image->info['extension'] ?? '', ['png', 'gif', 'webp'], true)) {
			imagealphablending($blank, false);
			imagefill($blank, 0, 0, imagecolorallocatealpha($blank, 0, 0, 0, 127));
			imagealphablending($blank, true);
			imagesavealpha($blank, true);
		} else {
			imagefill($blank, 0, 0, imagecolorallocate($blank, 255, 255, 255));
		}
		return $blank;
	}
}

if (!function_exists('_image_d7_handle')) {
	/**
	 * The Drupal 11 image holding the resource, which GD code may have replaced since the load.
	 */
	function _image_d7_handle(object $image): ?object
	{
		$resource = $image->resource ?? null;
		if (!($resource instanceof \GdImage)) {
			return $resource;
		}
		$handle = $image->handle ?? \Drupal::service('image.factory')->get(null, 'gd');
		$toolkit = $handle->getToolkit();
		$toolkit->setImage($resource);
		$toolkit->setType(
			match ($image->info['extension'] ?? '') {
				'gif' => IMAGETYPE_GIF,
				'jpg', 'jpeg' => IMAGETYPE_JPEG,
				'webp' => IMAGETYPE_WEBP,
				default => IMAGETYPE_PNG,
			},
		);
		$image->handle = $handle;
		return $handle;
	}
}

if (!function_exists('image_toolkit_invoke')) {
	/**
	 * Runs one operation on an image's toolkit, as Drupal 7's image_toolkit_invoke() did.
	 *
	 * @param string $method
	 *   Save, resize, crop, rotate or desaturate.
	 * @param object $image
	 *   An image from image_load().
	 * @param array<int, mixed> $params
	 *   The operation's arguments, in Drupal 7's order.
	 *
	 * @return bool
	 *   True on success. False when the operation is unknown, as Drupal 7 logged and returned.
	 */
	function image_toolkit_invoke($method, $image, array $params = [])
	{
		$resource = _image_d7_handle($image);
		if (
			$resource === null ||
			!in_array($method, ['save', 'resize', 'crop', 'rotate', 'desaturate'], true)
		) {
			\Drupal::logger('image')->error(
				'The selected image handling toolkit %toolkit can not correctly process %function.',
				[
					'%toolkit' => $image->toolkit ?? '',
					'%function' => 'image_' . ($image->toolkit ?? '') . '_' . $method,
				],
			);
			return false;
		}
		$done = match ($method) {
			'save' => $resource->save($params[0] ?? null),
			'resize' => $resource->resize($params[0], $params[1]),
			'crop' => $resource->crop(
				(int) $params[0],
				(int) $params[1],
				(int) $params[2],
				(int) $params[3],
			),
			'rotate' => $resource->rotate($params[0], _image_d7_background($params[1] ?? null)),
			'desaturate' => $resource->desaturate(),
		};
		if ($done && in_array($method, ['resize', 'crop', 'rotate'], true)) {
			$image->info['width'] = $resource->getWidth();
			$image->info['height'] = $resource->getHeight();
			if (($image->resource ?? null) instanceof \GdImage) {
				$image->resource = $resource->getToolkit()->getImage();
			}
		}
		return (bool) $done;
	}
}

if (!function_exists('image_save')) {
	/**
	 * Writes an image, as Drupal 7's image_save() did.
	 *
	 * @param object $image
	 *   An image from image_load().
	 * @param string|null $destination
	 *   The destination, or null to write over the source.
	 *
	 * @return bool
	 *   True on success.
	 */
	function image_save($image, $destination = null)
	{
		if (empty($destination)) {
			$destination = $image->source;
		}
		if ($return = image_toolkit_invoke('save', $image, [$destination])) {
			clearstatcache();
			$image->info = image_get_info($destination, $image->toolkit);
			if (\Drupal::service('file_system')->chmod($destination)) {
				return $return;
			}
		}
		return false;
	}
}

if (!function_exists('image_resize')) {
	/**
	 * Resizes an image to exact dimensions, as Drupal 7's image_resize() did.
	 *
	 * @param object $image
	 *   An image from image_load().
	 * @param int|float $width
	 *   The new width.
	 * @param int|float $height
	 *   The new height.
	 *
	 * @return bool
	 *   True on success.
	 */
	function image_resize($image, $width, $height)
	{
		return image_toolkit_invoke('resize', $image, [(int) round($width), (int) round($height)]);
	}
}

if (!function_exists('image_rotate')) {
	/**
	 * Rotates an image, as Drupal 7's image_rotate() did.
	 *
	 * @param object $image
	 *   An image from image_load().
	 * @param float $degrees
	 *   The angle, counter-clockwise.
	 * @param int|string|null $background
	 *   The background color, as an integer or a hex string, or null.
	 *
	 * @return bool
	 *   True on success.
	 */
	function image_rotate($image, $degrees, $background = null)
	{
		return image_toolkit_invoke('rotate', $image, [$degrees, $background]);
	}
}

if (!function_exists('image_crop')) {
	/**
	 * Crops an image, as Drupal 7's image_crop() did.
	 *
	 * A zero width or height is worked out from the other side and the image's aspect ratio.
	 *
	 * @param object $image
	 *   An image from image_load().
	 * @param int|float $x
	 *   The left edge.
	 * @param int|float $y
	 *   The top edge.
	 * @param int|float $width
	 *   The width.
	 * @param int|float $height
	 *   The height.
	 *
	 * @return bool
	 *   True on success.
	 */
	function image_crop($image, $x, $y, $width, $height)
	{
		$aspect = $image->info['height'] / $image->info['width'];
		if (empty($height)) {
			$height = $width / $aspect;
		}
		if (empty($width)) {
			$width = $height * $aspect;
		}
		$width = (int) round($width);
		$height = (int) round($height);
		return image_toolkit_invoke('crop', $image, [$x, $y, $width, $height]);
	}
}

if (!function_exists('image_desaturate')) {
	/**
	 * Converts an image to grayscale, as Drupal 7's image_desaturate() did.
	 *
	 * @param object $image
	 *   An image from image_load().
	 *
	 * @return bool
	 *   True on success.
	 */
	function image_desaturate($image)
	{
		return image_toolkit_invoke('desaturate', $image);
	}
}

if (!function_exists('image_dimensions_scale')) {
	/**
	 * Works out scaled dimensions in place, as Drupal 7's image_dimensions_scale() did.
	 *
	 * @param array<string, int|float> $dimensions
	 *   The width and height to scale, changed in place.
	 * @param int|float|null $width
	 *   The target width, or null.
	 * @param int|float|null $height
	 *   The target height, or null.
	 * @param bool $upscale
	 *   Whether the result may be larger than the source.
	 *
	 * @param-out array<string, int|float|null> $dimensions
	 *
	 * @return bool
	 *   False when the result would not change the size or would upscale without permission.
	 */
	function image_dimensions_scale(
		array &$dimensions,
		$width = null,
		$height = null,
		$upscale = false,
	) {
		$aspect = $dimensions['height'] / $dimensions['width'];
		if ($width && (!$height || $aspect < $height / $width)) {
			$height = (int) round($width * $aspect);
		} else {
			$width = (int) round($height / $aspect);
		}
		if (!$upscale && ($width >= $dimensions['width'] || $height >= $dimensions['height'])) {
			return false;
		}
		$dimensions['width'] = $width;
		$dimensions['height'] = $height;
		return true;
	}
}

if (!function_exists('image_scale')) {
	/**
	 * Scales an image, keeping its aspect ratio, as Drupal 7's image_scale() did.
	 *
	 * @param object $image
	 *   An image from image_load().
	 * @param int|float|null $width
	 *   The target width, or null.
	 * @param int|float|null $height
	 *   The target height, or null.
	 * @param bool $upscale
	 *   Whether to enlarge the image.
	 *
	 * @return bool
	 *   True on success, or when the size would not change.
	 */
	function image_scale($image, $width = null, $height = null, $upscale = false)
	{
		$dimensions = $image->info;
		if (!image_dimensions_scale($dimensions, $width, $height, $upscale)) {
			return true;
		}
		return image_resize($image, $dimensions['width'], $dimensions['height']);
	}
}

if (!function_exists('image_scale_and_crop')) {
	/**
	 * Scales an image to fill a box and crops the excess, as Drupal 7's function did.
	 *
	 * @param object $image
	 *   An image from image_load().
	 * @param int|float $width
	 *   The box width.
	 * @param int|float $height
	 *   The box height.
	 *
	 * @return bool
	 *   True on success.
	 */
	function image_scale_and_crop($image, $width, $height)
	{
		$scale = max($width / $image->info['width'], $height / $image->info['height']);
		$x = ($image->info['width'] * $scale - $width) / 2;
		$y = ($image->info['height'] * $scale - $height) / 2;
		if (image_resize($image, $image->info['width'] * $scale, $image->info['height'] * $scale)) {
			return image_crop($image, $x, $y, $width, $height);
		}
		return false;
	}
}

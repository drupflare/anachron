<?php

/**
 * @file
 * Drupal 7 functions from modules/image.
 */

declare(strict_types=1);

use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\image\Entity\ImageStyle;
use Drupal\image\ImageStyleInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;

if (!function_exists('image_styles')) {
	/**
	 * Returns every image style keyed by machine name, as Drupal 7's image_styles() did.
	 *
	 * @return array<string, array<string, mixed>>
	 *   The styles in Drupal 7's array shape.
	 */
	function image_styles()
	{
		$styles = [];
		foreach (ImageStyle::loadMultiple() as $name => $style) {
			$styles[$name] = _image_d7_style_array($style);
		}
		return $styles;
	}
}

if (!function_exists('image_style_load')) {
	/**
	 * Loads an image style by machine name or isid, as Drupal 7's image_style_load() did.
	 *
	 * @param string|null $name
	 *   The machine name.
	 * @param int|null $isid
	 *   The style id, used when no name is given.
	 * @param int|null $include
	 *   A storage flag the style must match, such as IMAGE_STORAGE_NORMAL.
	 *
	 * @return array<string, mixed>|false
	 *   The style array, or false when there is none.
	 */
	function image_style_load($name = null, $isid = null, $include = null)
	{
		if ($name !== null) {
			$style = ImageStyle::load($name);
		} elseif ($isid !== null) {
			$style = _image_d7_style_by_isid($isid);
		} else {
			return false;
		}
		if ($style === null) {
			return false;
		}
		$array = _image_d7_style_array($style);
		if ($include === null || $array['storage'] & (int) $include) {
			return $array;
		}
		return false;
	}
}

if (!function_exists('image_style_save')) {
	/**
	 * Creates, updates or renames an image style, as Drupal 7's image_style_save() did.
	 *
	 * A style given an isid that no longer matches a name is renamed. Drupal 11 cannot keep
	 * the old isid, because it is derived from the name.
	 *
	 * @param array<string, mixed> $style
	 *   The style, with name and optionally label and isid.
	 *
	 * @return array<string, mixed>
	 *   The input with is_new, and old_name for a rename.
	 */
	function image_style_save($style)
	{
		$label = $style['label'] ?? null;
		$entity = ImageStyle::load($style['name']);
		if ($entity === null && isset($style['isid'])) {
			$old = _image_d7_style_by_isid($style['isid']);
			if ($old !== null) {
				$style['old_name'] = $old->id();
				$entity = $old->createDuplicate();
				$entity->set('name', $style['name']);
				$entity->set('label', $label ?? $old->label());
				$entity->save();
				$old->flush();
				$old->delete();
				$entity->flush();
				return $style;
			}
		}
		if ($entity === null) {
			$entity = ImageStyle::create([
				'name' => $style['name'],
				'label' => $label ?: $style['name'],
			]);
			$style['is_new'] = true;
		} else {
			if ($label !== null) {
				$entity->set('label', $label);
			}
		}
		$entity->save();
		$entity->flush();
		return $style;
	}
}

if (!function_exists('image_effect_save')) {
	/**
	 * Adds or updates an effect on a style, as Drupal 7's image_effect_save() did.
	 *
	 * Returns false and writes nothing when the isid names no style. Drupal 7 wrote a row with
	 * no style in that case.
	 *
	 * @param array<string, mixed> $effect
	 *   The effect, with isid, name, data and weight, and ieid when it exists.
	 *
	 * @return array<string, mixed>|false
	 *   The effect with its ieid, or false when no style has the isid.
	 */
	function image_effect_save($effect)
	{
		$style = _image_d7_style_by_isid($effect['isid'] ?? 0);
		if ($style === null) {
			return false;
		}
		$configuration = [
			'id' => $effect['name'],
			'weight' => $effect['weight'] ?? 0,
			'data' => $effect['data'] ?? [],
		];
		if (!empty($effect['ieid'])) {
			foreach ($style->getEffects() as $instance) {
				if (_image_d7_ieid($instance->getUuid()) === (int) $effect['ieid']) {
					$instance->setConfiguration(['uuid' => $instance->getUuid()] + $configuration);
					break;
				}
			}
		} else {
			$uuid = $style->addImageEffect($configuration);
			$effect['ieid'] = _image_d7_ieid($uuid);
		}
		$style->save();
		$style->flush();
		return $effect;
	}
}

if (!function_exists('image_style_url')) {
	/**
	 * Returns the URL of an image style derivative, as Drupal 7's image_style_url() did.
	 *
	 * @param string $style_name
	 *   The image style machine name.
	 * @param string $path
	 *   A URI, or a path relative to the default files scheme.
	 *
	 * @return string
	 *   The derivative URL. A missing style gets a URL too, as Drupal 7 built one.
	 */
	function image_style_url($style_name, $path)
	{
		$style = ImageStyle::load($style_name) ?? ImageStyle::create(['name' => $style_name]);
		$uri = file_uri_scheme($path)
			? file_stream_wrapper_uri_normalize($path)
			: file_build_uri($path);
		$url = $style->buildUrl($uri);
		if (variable_get('image_suppress_itok_output', null)) {
			$key = ImageStyleInterface::TOKEN . '=';
			[$base, $query] = array_pad(explode('?', $url, 2), 2, '');
			$pairs = array_filter(
				explode('&', $query),
				static fn(string $pair): bool => $pair !== '' && !str_starts_with($pair, $key),
			);
			$url = $pairs ? $base . '?' . implode('&', $pairs) : $base;
		}
		$insecure = variable_get('image_allow_insecure_derivatives', null);
		$config_insecure = \Drupal::config('image.settings')->get('allow_insecure_derivatives');
		if ($insecure !== null && (bool) $insecure !== (bool) $config_insecure) {
			$shims = array_column(CompatibilityRecord::all(), 'shim');
			if (!in_array('image_style_url()', $shims, true)) {
				CompatibilityRecord::note(
					'image_style_url()',
					CompatibilityRecord::CHANGED,
					'image_allow_insecure_derivatives differs from config; delivery uses config',
				);
			}
		}
		return $url;
	}
}

if (!function_exists('image_effect_apply')) {
	/**
	 * Runs an effect's callback on an image, as Drupal 7's image_effect_apply() did.
	 *
	 * @param object $image
	 *   An image from image_load().
	 * @param array<string, mixed> $effect
	 *   The effect, with its effect callback and data.
	 *
	 * @return bool
	 *   The callback's result, or false when the callback does not exist.
	 */
	function image_effect_apply($image, $effect)
	{
		$function = $effect['effect callback'];
		if (function_exists($function)) {
			return $function($image, $effect['data']);
		}
		return false;
	}
}

if (!function_exists('image_crop_effect')) {
	/**
	 * Crops an image to an anchored box, as Drupal 7's image_crop_effect() did.
	 *
	 * @param object $image
	 *   An image from image_load(), changed in place.
	 * @param array<string, mixed> $data
	 *   The width, height and anchor.
	 *
	 * @return bool
	 *   True on success.
	 */
	function image_crop_effect(&$image, $data)
	{
		$data += ['anchor' => 'center-center'];
		[$x, $y] = explode('-', $data['anchor']);
		$x = _image_d7_filter_keyword($x, $image->info['width'], $data['width']);
		$y = _image_d7_filter_keyword($y, $image->info['height'], $data['height']);
		if (!image_crop($image, $x, $y, $data['width'], $data['height'])) {
			_image_d7_log_failure('crop', $image);
			return false;
		}
		return true;
	}
}

if (!function_exists('image_resize_effect')) {
	/**
	 * Resizes an image to exact dimensions, as Drupal 7's image_resize_effect() did.
	 *
	 * @param object $image
	 *   An image from image_load(), changed in place.
	 * @param array<string, mixed> $data
	 *   The width and height.
	 *
	 * @return bool
	 *   True on success.
	 */
	function image_resize_effect(&$image, $data)
	{
		if (!image_resize($image, $data['width'], $data['height'])) {
			_image_d7_log_failure('resize', $image);
			return false;
		}
		return true;
	}
}

if (!function_exists('image_scale_effect')) {
	/**
	 * Scales an image, as Drupal 7's image_scale_effect() did.
	 *
	 * @param object $image
	 *   An image from image_load(), changed in place.
	 * @param array<string, mixed> $data
	 *   The width, height and upscale flag.
	 *
	 * @return bool
	 *   True on success.
	 */
	function image_scale_effect(&$image, $data)
	{
		$data += ['width' => null, 'height' => null, 'upscale' => false];
		if (!image_scale($image, $data['width'], $data['height'], $data['upscale'])) {
			_image_d7_log_failure('scale', $image);
			return false;
		}
		return true;
	}
}

if (!function_exists('image_scale_and_crop_effect')) {
	/**
	 * Scales and crops an image to a box, as Drupal 7's image_scale_and_crop_effect() did.
	 *
	 * @param object $image
	 *   An image from image_load(), changed in place.
	 * @param array<string, mixed> $data
	 *   The width and height.
	 *
	 * @return bool
	 *   True on success.
	 */
	function image_scale_and_crop_effect(&$image, $data)
	{
		if (!image_scale_and_crop($image, $data['width'], $data['height'])) {
			_image_d7_log_failure('scale and crop', $image);
			return false;
		}
		return true;
	}
}

if (!function_exists('image_desaturate_effect')) {
	/**
	 * Converts an image to grayscale, as Drupal 7's image_desaturate_effect() did.
	 *
	 * @param object $image
	 *   An image from image_load(), changed in place.
	 * @param array<string, mixed> $data
	 *   Unused.
	 *
	 * @return bool
	 *   True on success.
	 */
	function image_desaturate_effect(&$image, $data)
	{
		if (!image_desaturate($image)) {
			_image_d7_log_failure('desaturate', $image);
			return false;
		}
		return true;
	}
}

if (!function_exists('image_rotate_effect')) {
	/**
	 * Rotates an image, as Drupal 7's image_rotate_effect() did.
	 *
	 * @param object $image
	 *   An image from image_load(), changed in place.
	 * @param array<string, mixed> $data
	 *   The degrees, bgcolor as #RGB or #RRGGBB, and random.
	 *
	 * @return bool
	 *   True on success.
	 */
	function image_rotate_effect(&$image, $data)
	{
		$data += ['degrees' => 0, 'bgcolor' => null, 'random' => false];
		$bgcolor = (string) $data['bgcolor'];
		if (strlen($bgcolor) == 4) {
			$bgcolor =
				$bgcolor[0] .
				$bgcolor[1] .
				$bgcolor[1] .
				$bgcolor[2] .
				$bgcolor[2] .
				$bgcolor[3] .
				$bgcolor[3];
		}
		$data['bgcolor'] = $bgcolor !== '' ? hexdec(str_replace('#', '0x', $bgcolor)) : null;
		if (!empty($data['random'])) {
			$degrees = abs((float) $data['degrees']);
			$data['degrees'] = rand((int) -$degrees, (int) $degrees);
		}
		if (!image_rotate($image, $data['degrees'], $data['bgcolor'])) {
			_image_d7_log_failure('rotate', $image);
			return false;
		}
		return true;
	}
}

if (!function_exists('image_resize_dimensions')) {
	/**
	 * Image dimensions callback; Resize, as Drupal 7's image_resize_dimensions() did.
	 *
	 * @param array<string, int|null> $dimensions
	 *   The width and height, changed in place.
	 * @param array<string, int> $data
	 *   The width and height of the effect.
	 */
	function image_resize_dimensions(array &$dimensions, array $data)
	{
		$dimensions['width'] = $data['width'];
		$dimensions['height'] = $data['height'];
	}
}

if (!function_exists('image_scale_dimensions')) {
	/**
	 * Image dimensions callback; Scale, as Drupal 7's image_scale_dimensions() did.
	 *
	 * @param array<string, int|float> $dimensions
	 *   The width and height, changed in place.
	 * @param array<string, mixed> $data
	 *   The width, height and upscale flag of the effect.
	 *
	 * @param-out array<string, int|float|null> $dimensions
	 */
	function image_scale_dimensions(array &$dimensions, array $data)
	{
		if ($dimensions['width'] && $dimensions['height']) {
			image_dimensions_scale($dimensions, $data['width'], $data['height'], $data['upscale']);
		}
	}
}

if (!function_exists('image_rotate_dimensions')) {
	/**
	 * Image dimensions callback; Rotate, as Drupal 7's image_rotate_dimensions() did.
	 *
	 * @param array<string, int|null> $dimensions
	 *   The width and height, changed in place.
	 * @param array<string, mixed> $data
	 *   The degrees and random flag of the effect.
	 */
	function image_rotate_dimensions(array &$dimensions, array $data)
	{
		if (
			!$data['random'] &&
			(int) $data['degrees'] == $data['degrees'] &&
			$data['degrees'] % 90 == 0
		) {
			if ($data['degrees'] % 180 != 0) {
				[$dimensions['width'], $dimensions['height']] = [
					$dimensions['height'],
					$dimensions['width'],
				];
			}
		} else {
			$dimensions['width'] = $dimensions['height'] = null;
		}
	}
}

if (!function_exists('theme_image_style')) {
	/**
	 * Returns the img markup of an image style, as Drupal 7's theme_image_style() did.
	 *
	 * @param array $variables
	 *   The style_name, path, width and height, plus the image attributes.
	 *
	 * @return string
	 *   The img element with the URL of the styled image.
	 */
	function theme_image_style($variables)
	{
		$dimensions = [
			'width' => $variables['width'],
			'height' => $variables['height'],
		];
		$style = \Drupal::entityTypeManager()
			->getStorage('image_style')
			->load($variables['style_name']);
		if ($style instanceof ImageStyle) {
			$style->transformDimensions($dimensions, $variables['path']);
		}
		$variables['width'] = $dimensions['width'];
		$variables['height'] = $dimensions['height'];
		$variables['path'] = image_style_url($variables['style_name'], $variables['path']);
		return theme('image', $variables);
	}
}

if (!function_exists('image_default_style_revert')) {
	/**
	 * Reverts an image style to the config its module ships, as Drupal 7's revert did.
	 *
	 * The style's derivatives are flushed first. Drupal 11 reads the module's config/install file
	 * for the style and writes it back as the config. A style with no shipped default is deleted.
	 *
	 * @param array<string, mixed> $style
	 *   An image style array from image_style_load().
	 *
	 * @return bool
	 *   True.
	 */
	function image_default_style_revert($style)
	{
		image_style_flush($style);
		$name = 'image.style.' . $style['name'];
		$default = _anachron_d7_image_style_default($name);
		if ($default !== null) {
			\Drupal::configFactory()->getEditable($name)->setData($default)->save();
		} else {
			ImageStyle::load($style['name'])?->delete();
		}
		return true;
	}
}

if (!function_exists('image_effect_delete')) {
	/**
	 * Deletes an image effect and flushes its style, as Drupal 7's image_effect_delete() did.
	 *
	 * @param array<string, mixed> $effect
	 *   An image effect array.
	 */
	function image_effect_delete($effect)
	{
		$style = _image_d7_style_by_isid($effect['isid']);
		if ($style === null) {
			return;
		}
		foreach ($style->getEffects() as $item) {
			if (_image_d7_ieid($item->getUuid()) === (int) $effect['ieid']) {
				$style->deleteImageEffect($item);
			}
		}
		$style->save();
		image_style_flush(_image_d7_style_array($style));
	}
}

if (!function_exists('image_style_flush')) {
	/**
	 * Deletes a style's derivatives in every writable stream wrapper, as Drupal 7's image_style_flush() did.
	 *
	 * Drupal 11 image style config is cached and invalidated on save, so Drupal 7's
	 * cache_clear_all() calls have no Drupal 11 counterpart and are not repeated.
	 *
	 * @param array<string, mixed> $style
	 *   An image style array.
	 */
	function image_style_flush($style)
	{
		$wrappers = \Drupal::service('stream_wrapper_manager')->getWrappers(
			StreamWrapperInterface::WRITE_VISIBLE,
		);
		foreach (array_keys($wrappers) as $wrapper) {
			if (file_exists($directory = $wrapper . '://styles/' . $style['name'])) {
				file_unmanaged_delete_recursive($directory);
			}
		}
		\Drupal::moduleHandler()->invokeAll('image_style_flush', [$style]);
	}
}

if (!function_exists('image_style_create_derivative')) {
	/**
	 * Builds an image style derivative from a source file, as Drupal 7's function did.
	 *
	 * @param array<string, mixed> $style
	 *   An image style array with its effects.
	 * @param string $source
	 *   Path of the source file.
	 * @param string $destination
	 *   Path or URI of the derivative.
	 *
	 * @return bool
	 *   True when the derivative was written, false otherwise.
	 */
	function image_style_create_derivative($style, $source, $destination)
	{
		if (!($image = image_load($source))) {
			return false;
		}
		$directory = drupal_dirname($destination);
		if (!file_prepare_directory($directory, FILE_CREATE_DIRECTORY | FILE_MODIFY_PERMISSIONS)) {
			\Drupal::logger('image')->error('Failed to create style directory: %directory', [
				'%directory' => $directory,
			]);
			return false;
		}
		foreach ($style['effects'] as $effect) {
			image_effect_apply($image, $effect);
		}
		if (!image_save($image, $destination)) {
			if (file_exists($destination)) {
				\Drupal::logger('image')->error(
					'Cached image file %destination already exists. There may be an issue with your rewrite configuration.',
					['%destination' => $destination],
				);
			}
			return false;
		}
		return true;
	}
}

if (!function_exists('image_style_path')) {
	/**
	 * Returns the URI of a style's derivative, as Drupal 7's image_style_path() did.
	 *
	 * @return string
	 *   The URI, such as public://styles/thumbnail/public/photo.jpg.
	 */
	function image_style_path($style_name, $uri)
	{
		$scheme = file_uri_scheme($uri);
		if ($scheme) {
			$path = file_uri_target($uri);
		} else {
			$path = $uri;
			$scheme = file_default_scheme();
		}
		return $scheme . '://styles/' . $style_name . '/' . $scheme . '/' . $path;
	}
}

if (!function_exists('image_resize_form')) {
	/**
	 * Returns the width and height fields of the resize effect form, as Drupal 7's function did.
	 *
	 * @param array<string, mixed> $data
	 *   The current configuration of the effect.
	 *
	 * @return array<string, mixed>
	 *   The form elements.
	 */
	function image_resize_form($data)
	{
		$form['width'] = [
			'#type' => 'textfield',
			'#title' => t('Width'),
			'#default_value' => $data['width'] ?? '',
			'#field_suffix' => ' ' . t('pixels'),
			'#required' => true,
			'#size' => 10,
			'#element_validate' => ['_anachron_d7_image_effect_integer_validate'],
			'#allow_negative' => false,
		];
		$form['height'] = [
			'#type' => 'textfield',
			'#title' => t('Height'),
			'#default_value' => $data['height'] ?? '',
			'#field_suffix' => ' ' . t('pixels'),
			'#required' => true,
			'#size' => 10,
			'#element_validate' => ['_anachron_d7_image_effect_integer_validate'],
			'#allow_negative' => false,
		];
		return $form;
	}
}

if (!function_exists('image_scale_form')) {
	/**
	 * Returns the scale effect form, as Drupal 7's image_scale_form() did.
	 *
	 * @param array<string, mixed> $data
	 *   The current configuration of the effect.
	 *
	 * @return array<string, mixed>
	 *   The form elements.
	 */
	function image_scale_form($data)
	{
		$form = image_resize_form($data);
		$form['#element_validate'] = ['_anachron_d7_image_effect_scale_validate'];
		$form['width']['#required'] = false;
		$form['height']['#required'] = false;
		$form['upscale'] = [
			'#type' => 'checkbox',
			'#default_value' => $data['upscale'] ?? 0,
			'#title' => t('Allow Upscaling'),
			'#description' => t('Let scale make images larger than their original size'),
		];
		return $form;
	}
}

if (!function_exists('image_field_instance_settings_form')) {
	/**
	 * Returns the image part of an image field instance settings form, as Drupal 7's function did.
	 *
	 * The file-generic elements (file directory, extensions, maximum size, description) are not
	 * added here, because the Drupal 7 file_field_instance_settings_form() is not ported. Callers
	 * that need them must add them.
	 *
	 * @param array<string, mixed> $field
	 *   The field array with settings.
	 * @param array<string, mixed> $instance
	 *   The instance array with settings.
	 *
	 * @return array<string, mixed>
	 *   The form elements.
	 */
	function image_field_instance_settings_form($field, $instance)
	{
		$settings = $instance['settings'];

		$max_resolution = explode('x', $settings['max_resolution']) + ['', ''];
		$form['max_resolution'] = [
			'#type' => 'item',
			'#title' => t('Maximum image resolution'),
			'#element_validate' => ['_anachron_d7_image_field_resolution_validate'],
			'#weight' => 4.1,
			'#field_prefix' => '<div class="container-inline">',
			'#field_suffix' => '</div>',
			'#description' => t(
				'The maximum allowed image size expressed as WIDTHxHEIGHT (e.g. 640x480). Leave blank for no restriction. If a larger image is uploaded, it will be resized to reflect the given width and height. Resizing images on upload will cause the loss of <a href="http://en.wikipedia.org/wiki/Exchangeable_image_file_format">EXIF data</a> in the image.',
			),
		];
		$form['max_resolution']['x'] = [
			'#type' => 'textfield',
			'#title' => t('Maximum width'),
			'#title_display' => 'invisible',
			'#default_value' => $max_resolution[0],
			'#size' => 5,
			'#maxlength' => 5,
			'#field_suffix' => ' x ',
		];
		$form['max_resolution']['y'] = [
			'#type' => 'textfield',
			'#title' => t('Maximum height'),
			'#title_display' => 'invisible',
			'#default_value' => $max_resolution[1],
			'#size' => 5,
			'#maxlength' => 5,
			'#field_suffix' => ' ' . t('pixels'),
		];

		$min_resolution = explode('x', $settings['min_resolution']) + ['', ''];
		$form['min_resolution'] = [
			'#type' => 'item',
			'#title' => t('Minimum image resolution'),
			'#element_validate' => ['_anachron_d7_image_field_resolution_validate'],
			'#weight' => 4.2,
			'#field_prefix' => '<div class="container-inline">',
			'#field_suffix' => '</div>',
			'#description' => t(
				'The minimum allowed image size expressed as WIDTHxHEIGHT (e.g. 640x480). Leave blank for no restriction. If a smaller image is uploaded, it will be rejected.',
			),
		];
		$form['min_resolution']['x'] = [
			'#type' => 'textfield',
			'#title' => t('Minimum width'),
			'#title_display' => 'invisible',
			'#default_value' => $min_resolution[0],
			'#size' => 5,
			'#maxlength' => 5,
			'#field_suffix' => ' x ',
		];
		$form['min_resolution']['y'] = [
			'#type' => 'textfield',
			'#title' => t('Minimum height'),
			'#title_display' => 'invisible',
			'#default_value' => $min_resolution[1],
			'#size' => 5,
			'#maxlength' => 5,
			'#field_suffix' => ' ' . t('pixels'),
		];

		$form['alt_field'] = [
			'#type' => 'checkbox',
			'#title' => t('Enable <em>Alt</em> field'),
			'#default_value' => $settings['alt_field'],
			'#description' => t(
				'The alt attribute may be used by search engines, screen readers, and when the image cannot be loaded.',
			),
			'#weight' => 10,
		];
		$form['title_field'] = [
			'#type' => 'checkbox',
			'#title' => t('Enable <em>Title</em> field'),
			'#default_value' => $settings['title_field'],
			'#description' => t(
				'The title attribute is used as a tooltip when the mouse hovers over the image.',
			),
			'#weight' => 11,
		];

		$form['default_image'] = [
			'#title' => t('Default image'),
			'#type' => 'managed_file',
			'#description' => t(
				"If no image is uploaded, this image will be shown on display and will override the field's default image.",
			),
			'#default_value' => $settings['default_image'],
			'#upload_location' => $field['settings']['uri_scheme'] . '://default_images/',
		];

		return $form;
	}
}

if (!function_exists('image_field_load')) {
	/**
	 * Merges the managed file rows into the image field items, as Drupal 7's hook did.
	 *
	 * Items whose file is missing become null, as the Drupal 7 file field did.
	 */
	function image_field_load($entity_type, $entities, $field, $instances, $langcode, &$items, $age)
	{
		$fids = [];
		foreach ($entities as $id => $entity) {
			foreach ($items[$id] as $item) {
				if (!empty($item['fid'])) {
					$fids[] = $item['fid'];
				}
			}
		}
		$files = file_load_multiple($fids);
		foreach ($entities as $id => $entity) {
			foreach ($items[$id] as $delta => $item) {
				if (empty($item['fid']) || !isset($files[$item['fid']])) {
					$items[$id][$delta] = null;
				} else {
					$items[$id][$delta] = array_merge((array) $files[$item['fid']], $item);
				}
			}
		}
	}
}

if (!function_exists('image_field_presave')) {
	/**
	 * Makes the files permanent and fills in missing dimensions, as Drupal 7's hook did.
	 */
	function image_field_presave($entity_type, $entity, $field, $instance, $langcode, &$items)
	{
		foreach ($items as $delta => $item) {
			if (empty($item['fid'])) {
				unset($items[$delta]);
				continue;
			}
			$file = file_load($item['fid']);
			if (empty($file)) {
				unset($items[$delta]);
				continue;
			}
			if (!$file->isPermanent()) {
				$file->setPermanent();
				file_save($file);
			}
		}

		foreach ($items as &$item) {
			if (!isset($item['width']) || !isset($item['height'])) {
				$file = file_load($item['fid']);
				$info = $file ? image_get_info($file->getFileUri()) : false;
				if (is_array($info)) {
					$item['width'] = $info['width'];
					$item['height'] = $info['height'];
				}
			}
		}
		unset($item);
	}
}

if (!function_exists('image_field_insert')) {
	/**
	 * Adds a file usage for each file on a new entity, as Drupal 7's hook did.
	 */
	function image_field_insert($entity_type, $entity, $field, $instance, $langcode, &$items)
	{
		[$id] = entity_extract_ids($entity_type, $entity);
		foreach ($items as $item) {
			file_usage_add((object) $item, 'file', $entity_type, $id);
		}
	}
}

if (!function_exists('image_field_update')) {
	/**
	 * Adds usages for new files and releases the ones the entity dropped, as Drupal 7's hook did.
	 *
	 * The previous values come from $entity->original when set, or from the stored entity.
	 */
	function image_field_update($entity_type, $entity, $field, $instance, $langcode, &$items)
	{
		if (!isset($entity->{$field['field_name']})) {
			return;
		}
		[$id] = entity_extract_ids($entity_type, $entity);

		if (!empty($entity->revision)) {
			foreach ($items as $item) {
				file_usage_add((object) $item, 'file', $entity_type, $id);
			}
			return;
		}

		$current_fids = [];
		foreach ($items as $item) {
			$current_fids[] = $item['fid'];
		}

		$original =
			$entity->getOriginal() ??
			\Drupal::entityTypeManager()->getStorage($entity_type)->loadUnchanged($id);
		$original_fids = [];
		if ($original !== null) {
			foreach (
				_anachron_d7_original_field_fids($original, $field['field_name'])
				as $original_fid
			) {
				$original_fids[] = $original_fid;
				$original_file = file_load($original_fid);
				if (!in_array($original_fid, $current_fids) && $original_file) {
					_anachron_d7_file_field_delete_file(
						_file_d7_object($original_file),
						$entity_type,
						$id,
					);
				}
			}
		}

		foreach ($items as $item) {
			if (!in_array($item['fid'], $original_fids)) {
				file_usage_add((object) $item, 'file', $entity_type, $id);
			}
		}
	}
}

if (!function_exists('image_field_delete')) {
	/**
	 * Releases the file usages of a deleted entity, as Drupal 7's hook did.
	 */
	function image_field_delete($entity_type, $entity, $field, $instance, $langcode, &$items)
	{
		[$id] = entity_extract_ids($entity_type, $entity);
		foreach ($items as $item) {
			_anachron_d7_file_field_delete_file($item, $entity_type, $id, 0);
		}
	}
}

if (!function_exists('image_field_delete_revision')) {
	/**
	 * Releases the file usage of each file in a deleted revision, as Drupal 7's hook did.
	 */
	function image_field_delete_revision(
		$entity_type,
		$entity,
		$field,
		$instance,
		$langcode,
		&$items,
	) {
		[$id] = entity_extract_ids($entity_type, $entity);
		foreach ($items as $delta => $item) {
			if (_anachron_d7_file_field_delete_file($item, $entity_type, $id)) {
				$items[$delta] = null;
			}
		}
	}
}

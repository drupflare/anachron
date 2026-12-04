<?php

/**
 * @file
 * Drupal 7 functions from modules/color.
 */

declare(strict_types=1);

if (!function_exists('_color_unpack')) {
	/**
	 * Splits a hex color into its red, green and blue channels, as Drupal 7's _color_unpack() did.
	 *
	 * @return array<int, int|float>
	 *   Red, green and blue from 0 to 255, or from 0 to 1 when $normalize is true.
	 */
	function _color_unpack($hex, $normalize = false)
	{
		$hex = substr($hex, 1);
		if (strlen($hex) === 3) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$c = hexdec($hex);
		$out = [];
		for ($i = 16; $i >= 0; $i -= 8) {
			$out[] = (($c >> $i) & 0xff) / ($normalize ? 255 : 1);
		}
		return $out;
	}
}

if (!function_exists('_color_gd')) {
	/**
	 * Returns the color index for a hex color, as Drupal 7's _color_gd() did for a truecolor image.
	 *
	 * The image argument is not used. Drupal 11 has no image color table, so the index is the
	 * packed truecolor value that GD returns for a truecolor image. Palette images get a
	 * different index from GD and are not reproduced.
	 *
	 * @param mixed $img
	 *   The image. Unused; see above.
	 * @param string $hex
	 *   The color as #rgb or #rrggbb.
	 *
	 * @return int
	 *   The color index.
	 */
	function _color_gd($img, $hex)
	{
		[$red, $green, $blue] = _color_unpack($hex);
		return _anachron_d7_color_index($red, $green, $blue);
	}
}

if (!function_exists('_color_blend')) {
	/**
	 * Blends two hex colors and returns the color index, as Drupal 7's _color_blend() did.
	 *
	 * Each channel is truncated to an integer, as GD takes it. The image argument and palette
	 * images are handled as in _color_gd(). An alpha outside 0 to 1 can give a channel outside
	 * 0 to 255, which GD's behavior is not reproduced for.
	 *
	 * @param mixed $img
	 *   The image. Unused; see _color_gd().
	 * @param string $hex1
	 *   The first color.
	 * @param string $hex2
	 *   The second color.
	 * @param float $alpha
	 *   The share of the second color.
	 *
	 * @return int
	 *   The color index.
	 */
	function _color_blend($img, $hex1, $hex2, $alpha)
	{
		$in1 = _color_unpack($hex1);
		$in2 = _color_unpack($hex2);
		$out = [];
		for ($i = 0; $i < 3; ++$i) {
			$out[] = (int) ($in1[$i] + ($in2[$i] - $in1[$i]) * $alpha);
		}
		return _anachron_d7_color_index($out[0], $out[1], $out[2]);
	}
}

if (!function_exists('_color_html_alter')) {
	/**
	 * Replaces the page's stylesheets with the recolored files, as Drupal 7's _color_html_alter() did.
	 *
	 * The match runs over the page's css array, not the theme's stylesheet list, because Drupal 11
	 * themes do not carry one. The styles string Drupal 7 rebuilt with drupal_get_css() is not
	 * produced; Drupal 11 renders stylesheets from attachments.
	 *
	 * @param array<string, mixed> $vars
	 *   The html preprocess variables, passed by reference.
	 */
	function _color_html_alter(&$vars)
	{
		$theme_key = \Drupal::theme()->getActiveTheme()->getName();
		$color_paths = variable_get('color_' . $theme_key . '_stylesheets', []);
		if (empty($color_paths)) {
			return;
		}
		foreach (array_keys($vars['css'] ?? []) as $old_path) {
			foreach ($color_paths as $color_path) {
				if (drupal_basename($old_path) === drupal_basename($color_path)) {
					$vars['css'][$old_path]['data'] = $color_path;
				}
			}
		}
	}
}

if (!function_exists('_color_page_alter')) {
	/**
	 * Replaces the logo with the color-altered logo, as Drupal 7's _color_page_alter() did.
	 *
	 * @param array<string, mixed> $vars
	 *   The page preprocess variables, passed by reference.
	 */
	function _color_page_alter(&$vars)
	{
		$theme_key = \Drupal::theme()->getActiveTheme()->getName();
		$logo = variable_get('color_' . $theme_key . '_logo');
		if (
			$logo &&
			!empty($vars['logo']) &&
			preg_match('!' . $theme_key . '/logo.png$!', $vars['logo'])
		) {
			$vars['logo'] = file_create_url($logo);
		}
	}
}

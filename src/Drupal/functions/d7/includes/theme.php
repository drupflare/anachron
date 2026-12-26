<?php

/**
 * @file
 * Drupal 7 functions from includes/theme.
 */

declare(strict_types=1);

use Drupal\Component\Utility\Html;

if (!function_exists('drupal_theme_rebuild')) {
	/**
	 * Clears the theme registry so it is rebuilt on next use, as Drupal 7's drupal_theme_rebuild() did.
	 */
	function drupal_theme_rebuild()
	{
		Drupal::service('theme.registry')->reset();
	}
}

if (!function_exists('drupal_theme_initialize')) {
	/**
	 * Sets the global theme names for the active theme, as Drupal 7's drupal_theme_initialize() did.
	 */
	function drupal_theme_initialize()
	{
		global $theme, $theme_key;
		if (isset($theme)) {
			return;
		}
		$theme = Drupal::service('theme.manager')->getActiveTheme()->getName();
		$theme_key = $theme;
	}
}

if (!function_exists('theme_get_registry')) {
	/**
	 * Returns the theme registry, as Drupal 7's theme_get_registry() did.
	 *
	 * Drupal 11 returns its whole registry. The $complete argument does not narrow it.
	 *
	 * @param bool $complete
	 *   Unused.
	 *
	 * @return array
	 *   The registry, keyed by theme hook.
	 */
	function theme_get_registry($complete = true)
	{
		return Drupal::service('theme.registry')->get();
	}
}

if (!function_exists('theme_enable')) {
	/**
	 * Enables a list of themes, as Drupal 7's theme_enable() did.
	 *
	 * @param string[] $theme_list
	 *   Theme machine names.
	 */
	function theme_enable($theme_list)
	{
		// drupal 11 dropped drupal 7's core themes
		Drupal::service('theme_installer')->install(
			array_values(array_map(anachron_theme_successor(...), $theme_list)),
		);
	}
}

if (!function_exists('theme_disable')) {
	/**
	 * Disables a list of themes, as Drupal 7's theme_disable() did.
	 *
	 * The default theme guard keeps Drupal 7's expression as written: the array_search() result is
	 * compared with FALSE inside the assignment, so $pos is a boolean and key 1 is unset.
	 *
	 * @param string[] $theme_list
	 *   Theme machine names.
	 */
	function theme_disable($theme_list)
	{
		if (
			$pos =
				array_search(Drupal::config('system.theme')->get('default'), $theme_list) !== false
		) {
			unset($theme_list[$pos]);
			if (empty($theme_list)) {
				return;
			}
		}
		// drupal 7 let a theme that was never enabled be disabled; drupal 11 throws
		$installed = Drupal::config('core.extension')->get('theme');
		if (is_array($installed)) {
			$theme_list = array_values(array_intersect($theme_list, array_keys($installed)));
		}
		if ($theme_list !== []) {
			Drupal::service('theme_installer')->uninstall($theme_list);
		}
	}
}

if (!function_exists('theme_links')) {
	/**
	 * Renders a list of links, as Drupal 7's theme_links() did.
	 *
	 * @param array $variables
	 *   The keys links, attributes and heading.
	 *
	 * @return string
	 *   The markup, or an empty string when there are no links.
	 */
	function theme_links($variables)
	{
		global $language_url;
		$links = (array) $variables['links'];
		$attributes = (array) $variables['attributes'];
		$heading = $variables['heading'];
		$output = '';

		if (!empty($links)) {
			if (!empty($heading)) {
				if (is_string($heading)) {
					$heading = ['text' => $heading, 'level' => 'h2'];
				}
				$output .= '<' . $heading['level'];
				if (!empty($heading['class'])) {
					$output .= drupal_attributes(['class' => $heading['class']]);
				}
				$output .= '>' . Html::escape($heading['text']) . '</' . $heading['level'] . '>';
			}

			$output .= '<ul' . drupal_attributes($attributes) . '>';
			$num_links = count($links);
			$i = 1;

			foreach ($links as $key => $link) {
				$class = [$key];
				if ($i == 1) {
					$class[] = 'first';
				}
				if ($i == $num_links) {
					$class[] = 'last';
				}
				if (
					isset($link['href']) &&
					($link['href'] == request_path() ||
						($link['href'] == '<front>' && drupal_is_front_page())) &&
					(empty($link['language']) ||
						(isset($language_url) &&
							$link['language']->language == $language_url->language))
				) {
					$class[] = 'active';
				}
				$output .= '<li' . drupal_attributes(['class' => $class]) . '>';

				if (isset($link['href'])) {
					$output .= l($link['title'], $link['href'], $link);
				} elseif (!empty($link['title'])) {
					if (empty($link['html'])) {
						$link['title'] = Html::escape($link['title']);
					}
					$span_attributes = isset($link['attributes'])
						? drupal_attributes($link['attributes'])
						: '';
					$output .= '<span' . $span_attributes . '>' . $link['title'] . '</span>';
				}

				$i++;
				$output .= "</li>\n";
			}

			$output .= '</ul>';
		}
		return $output;
	}
}

if (!function_exists('_theme_table_cell')) {
	/**
	 * Renders a table cell as HTML, as Drupal 7's _theme_table_cell() did.
	 *
	 * @param array|string $cell
	 *   The cell content, or an array with 'data', 'header' and attributes.
	 * @param bool $header
	 *   Whether the cell is a header cell.
	 *
	 * @return string
	 *   The <td> or <th> markup.
	 */
	function _theme_table_cell($cell, $header = false)
	{
		$attributes = '';

		if (is_array($cell)) {
			$data = $cell['data'] ?? '';
			if (is_array($data)) {
				$data = drupal_render($data);
			}
			$header = $header || isset($cell['header']);
			unset($cell['data'], $cell['header']);
			$attributes = drupal_attributes($cell);
		} else {
			$data = $cell;
		}

		if ($header) {
			return "<th$attributes>$data</th>";
		}
		return "<td$attributes>$data</td>";
	}
}

if (!function_exists('drupal_theme_access')) {
	/**
	 * Tells whether a theme may be used on this site, as Drupal 7's drupal_theme_access() did.
	 *
	 * A theme is accessible when it is enabled or it is the admin theme.
	 *
	 * @param object|string $theme
	 *   A theme record from list_themes(), or a theme name.
	 *
	 * @return bool
	 *   True when the theme is accessible.
	 */
	function drupal_theme_access($theme)
	{
		if (is_object($theme)) {
			return _anachron_d7_theme_access($theme);
		}
		$themes = list_themes();
		return isset($themes[$theme]) && _anachron_d7_theme_access($themes[$theme]);
	}
}

if (!function_exists('template_process_page')) {
	/**
	 * Fills the breadcrumb, title and messages of the page template, as Drupal 7's template_process_page() did.
	 *
	 * @param array $variables
	 *   The page template variables, changed in place.
	 */
	function template_process_page(&$variables)
	{
		if (!isset($variables['breadcrumb'])) {
			$variables['breadcrumb'] = theme('breadcrumb', [
				'breadcrumb' => drupal_get_breadcrumb(),
			]);
		}
		if (!isset($variables['title'])) {
			$variables['title'] = drupal_get_title();
		}
		if (!isset($variables['messages'])) {
			$variables['messages'] = !empty($variables['show_messages'])
				? theme('status_messages')
				: '';
		}
	}
}

if (!function_exists('theme_image')) {
	/**
	 * Returns the img markup for an image, as Drupal 7's theme_image() did.
	 *
	 * @param array $variables
	 *   The path, attributes and the optional width, height, alt and title.
	 *
	 * @return string
	 *   The img element.
	 */
	function theme_image($variables)
	{
		$attributes = $variables['attributes'];
		$attributes['src'] = file_create_url($variables['path']);
		foreach (['width', 'height', 'alt', 'title'] as $key) {
			if (isset($variables[$key])) {
				$attributes[$key] = $variables[$key];
			}
		}
		return '<img' . drupal_attributes($attributes) . ' />';
	}
}

if (!function_exists('_theme_load_registry')) {
	/**
	 * Returns the theme registry of a theme, as Drupal 7's _theme_load_registry() did.
	 *
	 * Drupal 11 keeps one registry for the active theme. The $complete flag does not
	 * select a different registry.
	 *
	 * @param object $theme
	 *   The theme record.
	 * @param string|null $base_theme
	 *   Ignored.
	 * @param string|null $theme_engine
	 *   Ignored.
	 * @param bool $complete
	 *   Ignored.
	 *
	 * @return array
	 *   The registry of theme hooks.
	 */
	function _theme_load_registry(
		$theme,
		$base_theme = null,
		$theme_engine = null,
		$complete = true,
	) {
		return \Drupal::service('theme.registry')->get();
	}
}

if (!function_exists('theme_table')) {
	/**
	 * Returns the HTML of a table, as Drupal 7's theme_table() did.
	 *
	 * Sortable headers come from tablesort_init() and tablesort_header(), as in Drupal 7.
	 *
	 * @param array $variables
	 *   The header, rows, attributes, caption, colgroups, sticky, empty and footer values.
	 *
	 * @return string
	 *   The table markup.
	 */
	function theme_table(array $variables)
	{
		$header = $variables['header'];
		$rows = $variables['rows'];
		$attributes = $variables['attributes'];
		$caption = $variables['caption'];
		$colgroups = $variables['colgroups'];
		$sticky = $variables['sticky'];
		$empty = $variables['empty'];

		if (!empty($header) && $sticky) {
			drupal_add_js('misc/tableheader.js');
			$attributes['class'][] = 'sticky-enabled';
		}

		$output = '<table' . drupal_attributes($attributes) . ">\n";

		if (isset($caption)) {
			$output .= '<caption>' . $caption . "</caption>\n";
		}

		if (!empty($colgroups)) {
			foreach ($colgroups as $colgroup) {
				$attributes = [];
				$cols = [];
				if (isset($colgroup['data'])) {
					foreach ($colgroup as $key => $value) {
						if ($key == 'data') {
							$cols = $value;
						} else {
							$attributes[$key] = $value;
						}
					}
				} else {
					$cols = $colgroup;
				}

				if (is_array($cols) && count($cols)) {
					$output .= ' <colgroup' . drupal_attributes($attributes) . '>';
					foreach ($cols as $col) {
						$output .= ' <col' . drupal_attributes($col) . ' />';
					}
					$output .= " </colgroup>\n";
				} else {
					$output .= ' <colgroup' . drupal_attributes($attributes) . " />\n";
				}
			}
		}

		if (empty($rows) && $empty) {
			$headerCount = 0;
			if (!empty($header)) {
				foreach ($header as $headerCell) {
					if (is_array($headerCell)) {
						$headerCount += $headerCell['colspan'] ?? 1;
					} else {
						$headerCount++;
					}
				}
			}
			$rows[] = [
				[
					'data' => $empty,
					'colspan' => $headerCount,
					'class' => ['empty', 'message'],
				],
			];
		}

		if (!empty($header)) {
			$ts = tablesort_init($header);
			$output .= !empty($rows) ? ' <thead><tr>' : ' <tr>';
			foreach ($header as $cell) {
				$cell = tablesort_header($cell, $header, $ts);
				$output .= _anachron_d7_theme_table_cell($cell, true);
			}
			$output .= !empty($rows) ? " </tr></thead>\n" : "</tr>\n";
		} else {
			$ts = [];
		}

		$sections = [];
		if (!empty($rows)) {
			$sections['tbody'] = $rows;
		}
		if (!empty($variables['footer'])) {
			$sections['tfoot'] = $variables['footer'];
		}

		foreach ($sections as $tag => $content) {
			$output .= '<' . $tag . ">\n";
			$flip = ['even' => 'odd', 'odd' => 'even'];
			$class = 'even';
			$defaultNoStriping = $tag === 'tfoot';

			foreach ($content as $row) {
				if (isset($row['data'])) {
					$cells = $row['data'];
					$noStriping = $row['no_striping'] ?? $defaultNoStriping;
					$attributes = $row;
					unset($attributes['data'], $attributes['no_striping']);
				} else {
					$cells = $row;
					$attributes = [];
					$noStriping = $defaultNoStriping;
				}

				if (!empty($cells)) {
					if (!$noStriping) {
						$class = $flip[$class];
						$attributes['class'][] = $class;
					}
					$output .= ' <tr' . drupal_attributes($attributes) . '>';
					$i = 0;
					foreach ($cells as $cell) {
						$cell = tablesort_cell($cell, $header, $ts, $i++);
						$output .= _anachron_d7_theme_table_cell($cell);
					}
					$output .= " </tr>\n";
				}
			}

			$output .= '</' . $tag . ">\n";
		}

		$output .= "</table>\n";
		return $output;
	}
}

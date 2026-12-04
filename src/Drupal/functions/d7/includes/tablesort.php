<?php

/**
 * @file
 * Drupal 7 functions from includes/tablesort.
 */

declare(strict_types=1);

if (!function_exists('tablesort_init')) {
	/**
	 * Returns the table sort context, as Drupal 7's tablesort_init() did.
	 *
	 * @param array $header
	 *   The table header in the theme_table() format.
	 *
	 * @return array
	 *   The sort name, SQL field, sort direction and query parameters.
	 */
	function tablesort_init($header)
	{
		$ts = _anachron_d7_tablesort_order($header);
		$ts['sort'] = _anachron_d7_tablesort_sort($header);
		$ts['query'] = tablesort_get_query_parameters();
		return $ts;
	}
}

if (!function_exists('tablesort_header')) {
	/**
	 * Formats a sortable column header, as Drupal 7's tablesort_header() did.
	 *
	 * @param array|string $cell
	 *   The header cell.
	 * @param array $header
	 *   The table header in the theme_table() format.
	 * @param array $ts
	 *   The context from tablesort_init().
	 *
	 * @return array|string
	 *   The formatted cell.
	 */
	function tablesort_header($cell, $header, $ts)
	{
		if (is_array($cell) && isset($cell['field'])) {
			$title = t('sort by @s', ['@s' => $cell['data']]);
			if ($cell['data'] == $ts['name']) {
				$ts['sort'] = $ts['sort'] == 'asc' ? 'desc' : 'asc';
				$cell['class'][] = 'active';
				$image = theme('tablesort_indicator', ['style' => $ts['sort']]);
			} else {
				$ts['sort'] = 'asc';
				$image = '';
			}
			$cell['data'] = l($cell['data'] . $image, \Drupal::service('path.current')->getPath(), [
				'attributes' => ['title' => [(string) $title]],
				'query' => array_merge($ts['query'], [
					'sort' => $ts['sort'],
					'order' => $cell['data'],
				]),
				'html' => true,
			]);

			unset($cell['field'], $cell['sort']);
		}
		return $cell;
	}
}

if (!function_exists('tablesort_cell')) {
	/**
	 * Marks a body cell in the active sort column, as Drupal 7's tablesort_cell() did.
	 *
	 * @param array|string $cell
	 *   The body cell.
	 * @param array $header
	 *   The table header in the theme_table() format.
	 * @param array $ts
	 *   The context from tablesort_init().
	 * @param int $i
	 *   The column index.
	 *
	 * @return array|string
	 *   The cell, with the 'active' class when it is in the sorted column.
	 */
	function tablesort_cell($cell, $header, $ts, $i)
	{
		if (
			isset($header[$i]['data']) &&
			$header[$i]['data'] == $ts['name'] &&
			!empty($header[$i]['field'])
		) {
			if (is_array($cell)) {
				$cell['class'][] = 'active';
			} else {
				$cell = ['data' => $cell, 'class' => ['active']];
			}
		}
		return $cell;
	}
}

if (!function_exists('tablesort_get_query_parameters')) {
	/**
	 * Returns the query parameters that table sort links keep, as Drupal 7 did.
	 *
	 * @return array
	 *   The current query minus the 'q', 'sort' and 'order' parameters.
	 */
	function tablesort_get_query_parameters()
	{
		return drupal_get_query_parameters(\Drupal::request()->query->all(), [
			'q',
			'sort',
			'order',
		]);
	}
}

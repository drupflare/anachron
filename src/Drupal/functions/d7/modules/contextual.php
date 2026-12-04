<?php

/**
 * @file
 * Drupal 7 functions from modules/contextual.
 */

declare(strict_types=1);

if (!function_exists('contextual_pre_render_links')) {
	/**
	 * Builds the contextual links of an element, as Drupal 7's contextual_pre_render_links() did.
	 *
	 * @param array $element
	 *   The element with '#contextual_links'.
	 *
	 * @return array
	 *   The element with '#links', or '#printed' when there are no links.
	 */
	function contextual_pre_render_links($element)
	{
		$items = [];
		foreach ($element['#contextual_links'] as $module => $args) {
			$items += menu_contextual_links($module, $args[0], $args[1]);
		}

		$links = [];
		foreach ($items as $class => $item) {
			$class = drupal_html_class($class);
			$links[$class] = [
				'title' => $item['title'],
				'href' => $item['href'],
			];
			$item['localized_options'] += ['query' => []];
			$item['localized_options']['query'] += drupal_get_destination();
			$links[$class] += $item['localized_options'];
		}
		$element['#links'] = $links;

		drupal_alter('contextual_links_view', $element, $items);

		if (empty($element['#links'])) {
			$element['#printed'] = true;
		}
		return $element;
	}
}

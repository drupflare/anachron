<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Render\Markup;
use Drupal\Core\Security\TrustedCallbackInterface;

/**
 * Renders the Drupal 7 `styles`, `scripts` and `markup` element types.
 *
 * Drupal 7 items are file, external or inline; `styles` and `scripts` attach each one to the page
 * head, and a `setting` script item merges into `drupalSettings`. Drupal 11 has no grouping or
 * aggregation hook for these items, so the `#group_callback` and `#aggregate_callback` keys are
 * not called.
 */
final class LegacyElementRenderer implements TrustedCallbackInterface
{
	public static function trustedCallbacks(): array
	{
		return ['preRenderStyles', 'preRenderScripts', 'preRenderMarkup', 'preRenderCheckMarkup'];
	}

	/**
	 * Drupal 7 check_markup() took `$cache` where Drupal 11 reads the filter types to skip.
	 *
	 * @param array<string, mixed> $element
	 *
	 * @return array<string, mixed>
	 */
	public static function preRenderCheckMarkup(array $element): array
	{
		if (!is_array($element['#filter_types_to_skip'] ?? [])) {
			$element['#filter_types_to_skip'] = [];
		}
		return $element;
	}

	/**
	 * Attaches each `styles` item as a link or an inline style, in weight order.
	 *
	 * @param array<string, mixed> $element
	 *
	 * @return array<string, mixed>
	 */
	public static function preRenderStyles(array $element): array
	{
		foreach (self::sortedItems($element) as $key => $item) {
			$media = (string) ($item['media'] ?? 'all');
			if (($item['type'] ?? 'file') === 'inline') {
				$tag = [
					'#tag' => 'style',
					'#value' => Markup::create((string) $item['data']),
					'#attributes' => ['media' => $media],
				];
			} else {
				$tag = [
					'#tag' => 'link',
					'#attributes' => [
						'rel' => 'stylesheet',
						'href' => self::href($item),
						'media' => $media,
					],
				];
			}
			$element['#attached']['html_head'][] = [$tag, "anachron_style:$key"];
		}
		return $element;
	}

	/**
	 * Attaches each `scripts` item to the head, and merges `setting` items into `drupalSettings`.
	 *
	 * A footer-scope item is attached to the head too, because Drupal 11's html_head attachment
	 * has no footer position.
	 *
	 * @param array<string, mixed> $element
	 *
	 * @return array<string, mixed>
	 */
	public static function preRenderScripts(array $element): array
	{
		foreach (self::sortedItems($element) as $key => $item) {
			$type = $item['type'] ?? 'file';
			if ($type === 'setting') {
				$element['#attached']['drupalSettings'] = NestedArray::mergeDeep(
					$element['#attached']['drupalSettings'] ?? [],
					(array) $item['data'],
				);
				continue;
			}
			$tag =
				$type === 'inline'
					? ['#tag' => 'script', '#value' => Markup::create((string) $item['data'])]
					: ['#tag' => 'script', '#attributes' => ['src' => self::href($item)]];
			$element['#attached']['html_head'][] = [$tag, "anachron_script:$key"];
		}
		return $element;
	}

	/**
	 * Drops `#children`; core prepends `#markup` to it, so copying `#markup` here printed it twice.
	 *
	 * @param array<string, mixed> $element
	 *
	 * @return array<string, mixed>
	 */
	public static function preRenderMarkup(array $element): array
	{
		unset($element['#children']);
		return $element;
	}

	/**
	 * @param array<string, mixed> $element
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function sortedItems(array $element): array
	{
		$items = array_filter($element['#items'] ?? [], 'is_array');
		uasort(
			$items,
			static fn(array $a, array $b): int => ($a['weight'] ?? 0) <=> ($b['weight'] ?? 0),
		);
		return $items;
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private static function href(array $item): string
	{
		$data = (string) $item['data'];
		if (($item['type'] ?? 'file') === 'external') {
			return $data;
		}
		return \Drupal::request()->getBasePath() . '/' . ltrim($data, '/');
	}
}

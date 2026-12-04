<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Filter;

use Drupal\filter\FilterProcessResult;
use Drupal\filter\Plugin\FilterBase;

/**
 * Runs the process callback of a Drupal 7 filter that has no Drupal 11 plugin of its own.
 */
final class LegacyFilter extends FilterBase
{
	/**
	 * {@inheritdoc}
	 */
	public function process($text, $langcode)
	{
		$name = (string) ($this->settings['d7_filter'] ?? substr($this->getPluginId(), 7));
		$callback = filter_get_filters()[$name]['process callback'] ?? null;
		if ($callback === null) {
			return new FilterProcessResult($text);
		}
		$filter = (object) ['name' => $name, 'settings' => $this->settings['d7_settings'] ?? []];
		$format = (object) ['format' => ''];
		return new FilterProcessResult(
			(string) $callback($text, $filter, $format, $langcode, false, ''),
		);
	}
}

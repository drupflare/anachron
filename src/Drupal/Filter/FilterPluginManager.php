<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Filter;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\filter\Attribute\Filter;
use Drupal\filter\FilterPluginManager as CoreFilterPluginManager;
use Drupal\filter\Plugin\FilterInterface;

/**
 * Adds the legacy_filter plugin, which runs a Drupal 7 filter's process callback.
 *
 * The plugin class sits outside every scanned Plugin namespace, because discovery gives a class
 * from a namespace that is not a module no provider and fails on it.
 */
final class FilterPluginManager extends CoreFilterPluginManager
{
	/**
	 * {@inheritdoc}
	 */
	protected function findDefinitions()
	{
		$definitions = parent::findDefinitions();
		$attribute = new Filter(
			id: 'legacy_filter',
			title: new TranslatableMarkup('Drupal 7 filter'),
			type: FilterInterface::TYPE_TRANSFORM_IRREVERSIBLE,
		);
		$attribute->setClass(LegacyFilter::class);
		$attribute->setProvider('filter');
		$definitions['legacy_filter'] = $attribute->get();
		// a format keys its filters by plugin ID, so each Drupal 7 filter needs a plugin of its own
		$this->moduleHandler->invokeAllWith('filter_info', function (
			callable $hook,
			string $module,
		) use (&$definitions) {
			foreach ((array) $hook() as $name => $info) {
				$plugin = new Filter(
					id: 'legacy_' . $name,
					title: new TranslatableMarkup('@title', [
						'@title' => (string) ($info['title'] ?? $name),
					]),
					type: FilterInterface::TYPE_TRANSFORM_IRREVERSIBLE,
				);
				$plugin->setClass(LegacyFilter::class);
				$plugin->setProvider($module);
				$definitions['legacy_' . $name] = $plugin->get();
			}
		});
		return $definitions;
	}
}

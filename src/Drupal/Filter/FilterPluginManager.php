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
		return $definitions;
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Field;

use Drupal\Core\Field\WidgetPluginManager as CoreWidgetPluginManager;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * Core's widget manager, with Drupal 7 widget settings and a way past a missing widget.
 */
final class WidgetPluginManager extends CoreWidgetPluginManager
{
	/**
	 * Builds a widget, re-reading the definitions once for a Drupal 7 widget enabled mid-request.
	 *
	 * @param string $plugin_id
	 *   The widget id.
	 * @param array<string, mixed> $configuration
	 *   The widget configuration.
	 */
	public function createInstance($plugin_id, array $configuration = [])
	{
		if (
			str_starts_with($plugin_id, 'retrofit_field_widget:') &&
			!$this->hasDefinition($plugin_id)
		) {
			$this->clearCachedDefinitions();
			$known = $this->getDefinitions();
			if (!isset($known[$plugin_id])) {
				CompatibilityRecord::note(
					'field widget',
					CompatibilityRecord::CHANGED,
					"$plugin_id is not declared, so a text box is used",
				);
				$plugin_id = 'string_textfield';
			}
		}
		return parent::createInstance($plugin_id, $configuration);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getDefaultSettings($type)
	{
		$definition = $this->getDefinition($type, false);
		return parent::getDefaultSettings($type) + ($definition['settings'] ?? []);
	}
}

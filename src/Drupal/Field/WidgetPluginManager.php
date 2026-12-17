<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Field;

use Drupal\Core\Field\WidgetPluginManager as CoreWidgetPluginManager;

final class WidgetPluginManager extends CoreWidgetPluginManager
{
	/**
	 * @return array<string, mixed>
	 */
	public function getDefaultSettings($type)
	{
		$definition = $this->getDefinition($type, false);
		return parent::getDefaultSettings($type) + ($definition['settings'] ?? []);
	}
}

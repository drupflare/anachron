<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Field;

use Drupal\Core\Field\FormatterPluginManager as CoreFormatterPluginManager;

final class FormatterPluginManager extends CoreFormatterPluginManager
{
	/**
	 * @return array<string, mixed>
	 */
	public function getDefaultSettings($type)
	{
		$definition = $this->getDefinition($type, false);
		return parent::getDefaultSettings($type) +
			($definition['field_formatter_info']['settings'] ?? []);
	}
}

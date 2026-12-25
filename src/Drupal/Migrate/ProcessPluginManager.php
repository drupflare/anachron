<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Migrate;

use Drupal\migrate\Plugin\MigratePluginManager;

/**
 * Migrate process plugin manager that swaps in the field-instance settings plugin with a sort fix.
 */
final class ProcessPluginManager extends MigratePluginManager
{
	/**
	 * {@inheritdoc}
	 */
	public function getDefinition($plugin_id, $exception_on_invalid = true)
	{
		$definition = parent::getDefinition($plugin_id, $exception_on_invalid);
		if ($plugin_id === 'd7_field_instance_settings' && is_array($definition)) {
			$definition['class'] = FieldInstanceSettings::class;
		}
		return $definition;
	}
}

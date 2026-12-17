<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Extension\ModuleInstaller;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheSchema;

/**
 * Gives a Drupal 7 cache table the Drupal 11 cache columns when its module is installed.
 *
 * The installer calls a module's schema function itself instead of asking the module handler.
 */
class LegacyModuleInstaller extends ModuleInstaller
{
	protected function invoke(string $module, string $hook, array $args = []): mixed
	{
		$result = parent::invoke($module, $hook, $args);
		if ($hook !== 'schema' || !is_array($result)) {
			return $result;
		}
		return LegacyCacheSchema::withBackendColumns($result);
	}
}

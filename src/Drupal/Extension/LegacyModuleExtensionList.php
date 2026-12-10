<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleExtensionList;

/**
 * The module list, where a delivered module wins over the pack's copy of the same name.
 */
class LegacyModuleExtensionList extends ModuleExtensionList
{
	/**
	 * Swaps each pack copy for the delivered copy found by the scan.
	 *
	 * @return \Drupal\Core\Extension\Extension[]
	 *   The extensions keyed by name.
	 */
	protected function doScanExtensions()
	{
		if (DeliveredModules::refresh($this->root)) {
			LegacyExtensionDiscovery::forget($this->root);
		}
		$extensions = parent::doScanExtensions();
		foreach ($extensions as $name => $extension) {
			$twin = DeliveredModules::twin($this->root, (string) $name, $extension->getPathname());
			if ($twin === null) {
				continue;
			}
			$extensions[$name] = new Extension($this->root, 'module', $twin, "$name.module");
		}
		return $extensions;
	}

	/**
	 * Returns the info file path, preferring the delivered copy over a stored pack path.
	 *
	 * @param string $extension_name
	 *   The module name.
	 */
	public function getPathname($extension_name)
	{
		$pathname = parent::getPathname($extension_name);
		return DeliveredModules::twin($this->root, (string) $extension_name, $pathname) ??
			$pathname;
	}
}

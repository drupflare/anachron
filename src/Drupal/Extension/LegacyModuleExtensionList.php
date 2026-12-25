<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Extension\Exception\UnknownExtensionException;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleExtensionList;

/**
 * The module list, where a delivered module wins over the pack's copy of the same name.
 */
class LegacyModuleExtensionList extends ModuleExtensionList
{
	/**
	 * The scan kept while the list is built, so a path lookup made by a hook does not rebuild it.
	 *
	 * @var \Drupal\Core\Extension\Extension[]|null
	 */
	private ?array $buildScan = null;

	/**
	 * Builds the list with its scan kept, since the list is not cached until the build returns.
	 *
	 * @return \Drupal\Core\Extension\Extension[]
	 *   Processed extension objects, keyed by machine name.
	 */
	protected function doList()
	{
		$this->buildScan = $this->doScanExtensions();
		try {
			return parent::doList();
		} finally {
			$this->buildScan = null;
		}
	}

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
		if ($this->buildScan !== null && !isset($this->addedPathNames[$extension_name])) {
			if (!isset($this->buildScan[$extension_name])) {
				throw new UnknownExtensionException("The module $extension_name does not exist.");
			}
			$pathname = $this->buildScan[$extension_name]->getPathname();
		} else {
			$pathname = parent::getPathname($extension_name);
		}
		return DeliveredModules::twin($this->root, (string) $extension_name, $pathname) ??
			$pathname;
	}
}

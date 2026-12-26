<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Utils;

use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleExtensionList;

final class TestModuleExtensionList extends ModuleExtensionList
{
	protected function doScanExtensions()
	{
		$extensions = parent::doScanExtensions();
		$test_modules = [
			'menu_example',
			'menu_controller_example',
			'theming_example',
			'include_hooks_example',
			'legacy_hooks_example',
			'cache_shape_example',
			'anachron_link',
			'anachron_needs_body',
			'anachron_adds_body',
			'serial_key_example',
			'efq_alter_example',
		];
		foreach ($test_modules as $test_module) {
			$extensions[$test_module] = new Extension(
				$this->root,
				'module',
				"../../tests/fixtures/retrofit/$test_module/$test_module.info.yml",
				"$test_module.module",
			);
		}
		return $extensions;
	}
}

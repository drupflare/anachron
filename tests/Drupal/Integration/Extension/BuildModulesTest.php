<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Extension;

use Drupal\Core\DrupalKernel;
use Drupflare\Anachron\Drupal\Extension\BuildModules;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class BuildModulesTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['compile_alter_example'];
	}

	public function testModuleExistsAnswersFromTheBuildListWhenNoContainerIsSet(): void
	{
		$container = \Drupal::getContainer();
		BuildModules::record(['system' => [], 'node' => []]);
		\Drupal::unsetContainer();
		try {
			self::assertTrue(module_exists('node'));
			self::assertFalse(module_exists('user'));
		} finally {
			\Drupal::setContainer($container);
			BuildModules::reset();
		}
	}

	public function testModuleListAnswersFromTheBuildListWhenNoContainerIsSet(): void
	{
		$container = \Drupal::getContainer();
		BuildModules::record(['system' => [], 'node' => []]);
		\Drupal::unsetContainer();
		try {
			self::assertSame(['node' => 'node', 'system' => 'system'], module_list(sort: true));
		} finally {
			\Drupal::setContainer($container);
			BuildModules::reset();
		}
	}

	public function testModuleExistsWithNoContainerAndNoBuildStillThrows(): void
	{
		$container = \Drupal::getContainer();
		BuildModules::reset();
		\Drupal::unsetContainer();
		try {
			$this->expectException(\Throwable::class);
			module_exists('system');
		} finally {
			\Drupal::setContainer($container);
		}
	}

	public function testAnImplementsAlterThatAsksModuleExistsSurvivesAColdCompile(): void
	{
		$GLOBALS['compile_alter_example_seen'] = [];
		$kernel = $this->container->get('kernel');
		self::assertInstanceOf(DrupalKernel::class, $kernel);
		$container = \Drupal::getContainer();
		\Drupal::unsetContainer();
		try {
			$kernel->rebuildContainer();
		} finally {
			\Drupal::setContainer($container);
		}

		$seen = $GLOBALS['compile_alter_example_seen'];
		self::assertNotSame([], $seen);
		foreach ($seen as $answers) {
			self::assertTrue($answers['system']);
			self::assertFalse($answers['no_such_module']);
		}
	}
}

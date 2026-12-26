<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleHandlerInterface;
use PHPUnit\Framework\TestCase;

final class ModuleExistsTest extends TestCase
{
	protected function tearDown(): void
	{
		\Drupal::unsetContainer();
	}

	public function testADrupalSevenCoreModuleIsAskedForUnderItsDrupalElevenName(): void
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->expects($this->once())->method('moduleExists')->with('menu_ui')->willReturn(true);
		$container = new ContainerBuilder();
		$container->set('module_handler', $handler);
		\Drupal::setContainer($container);

		self::assertTrue(module_exists('menu'));
	}
}

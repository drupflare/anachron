<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class ShortcutModuleTest extends TestCase
{
	protected function tearDown(): void
	{
		\Drupal::unsetContainer();
	}

	/**
	 * Registers the given services in a fake container.
	 *
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	public function testShortcutSetsListsSetsWithoutLinks(): void
	{
		$set = $this->createMock(ConfigEntityInterface::class);
		$set->method('id')->willReturn('default');
		$set->method('label')->willReturn('Default');
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('loadMultiple')->willReturn(['default' => $set]);
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('getStorage')->with('shortcut_set')->willReturn($storage);
		$this->useServices(['entity_type.manager' => $manager]);

		$sets = shortcut_sets();
		$this->assertSame(['default'], array_keys($sets));
		$this->assertSame('Default', $sets['default']->title);
	}
}

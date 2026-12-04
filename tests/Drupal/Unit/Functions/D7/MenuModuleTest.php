<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\filter\Entity\FilterFormat;
use Drupflare\Anachron\Drupal\Entity\Role;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class MenuModuleTest extends TestCase
{
	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository->method('getEntityTypeFromClass')->willReturnCallback(
			fn(string $class) => match ($class) {
				Role::class => 'user_role',
				FilterFormat::class => 'filter_format',
				default => 'user',
			},
		);
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler->method('getModuleList')->willReturn([]);
		$services += [
			'entity_type.repository' => $repository,
			'module_handler' => $moduleHandler,
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	private function storage(array $loaded): EntityStorageInterface
	{
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->willReturnCallback(fn($id) => $loaded[$id] ?? null);
		$storage
			->method('loadMultiple')
			->willReturnCallback(
				fn(?array $ids) => $ids === null
					? $loaded
					: array_intersect_key($loaded, array_flip($ids)),
			);
		return $storage;
	}

	private function entityTypeManager(array $storages): EntityTypeManagerInterface
	{
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('hasDefinition')->willReturn(true);
		$manager->method('getStorage')->willReturnCallback(fn($type) => $storages[$type]);
		return $manager;
	}

	public function testMenuLoadReturnsD7Shape(): void
	{
		$menu = new class {
			public function label(): string
			{
				return 'Main navigation';
			}

			public function getDescription(): string
			{
				return 'Site links';
			}
		};
		$this->container([
			'entity_type.manager' => $this->entityTypeManager([
				'menu' => $this->storage(['main' => $menu]),
			]),
		]);

		self::assertSame(
			[
				'menu_name' => 'main-menu',
				'title' => 'Main navigation',
				'description' => 'Site links',
			],
			menu_load('main-menu'),
		);
		self::assertFalse(menu_load('missing'));
	}
}

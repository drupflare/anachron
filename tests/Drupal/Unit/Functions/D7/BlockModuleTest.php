<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class BlockModuleTest extends TestCase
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

	public function testBlockCustomBlockGetReturnsRowOrFalse(): void
	{
		$block = $this->createMock(ContentEntityInterface::class);
		$block->method('id')->willReturn('7');
		$block->method('label')->willReturn('Promo');
		$block->method('hasField')->willReturn(true);
		$block
			->method('get')
			->with('body')
			->willReturn(new D7TailBodyField('<p>x</p>', 'basic_html'));
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->willReturnCallback(fn($id) => $id === 7 ? $block : null);
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('getStorage')->with('block_content')->willReturn($storage);
		$this->useServices(['entity_type.manager' => $manager]);

		$this->assertSame(
			['bid' => 7, 'info' => 'Promo', 'body' => '<p>x</p>', 'format' => 'basic_html'],
			block_custom_block_get(7),
		);
		$this->assertFalse(block_custom_block_get(8));
	}
}

final class D7TailBodyField
{
	public function __construct(public string $value, public string $format) {}

	public function isEmpty(): bool
	{
		return $this->value === '';
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ToolbarModuleTest extends TestCase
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

	public function testToolbarIsCollapsedReadsCookie(): void
	{
		$stack = $this->createMock(RequestStack::class);
		$stack
			->method('getCurrentRequest')
			->willReturnOnConsecutiveCalls(
				Request::create('/'),
				Request::create('/', 'GET', [], ['Drupal_toolbar_collapsed' => '1']),
			);
		$this->useServices(['request_stack' => $stack]);

		$this->assertSame(0, _toolbar_is_collapsed());
		$this->assertSame('1', _toolbar_is_collapsed());
	}
}

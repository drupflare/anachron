<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal\Core\State\StateInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class AggregatorModuleTest extends TestCase
{
	protected function tearDown(): void
	{
		\Drupal::unsetContainer();
		parent::tearDown();
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	public function testAggregatorFilterXssKeepsTheDefaultAllowedTags(): void
	{
		$state = $this->createMock(StateInterface::class);
		$state->method('get')->willReturnArgument(1);
		$this->useServices(['state' => $state]);

		$this->assertSame('<b>ok</b>x', aggregator_filter_xss('<b>ok</b><script>x</script>'));
		$this->assertSame(
			'<a href="http://example.test">l</a>',
			aggregator_filter_xss('<a href="http://example.test">l</a>'),
		);
	}
}

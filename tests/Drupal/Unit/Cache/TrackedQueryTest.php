<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Cache;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupflare\Anachron\Drupal\Cache\TrackedQuery;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class TrackedQueryTest extends TestCase
{
	/**
	 * @var array<int, array{string, string}>
	 */
	private array $logged = [];

	protected function setUp(): void
	{
		$channel = $this->createMock(LoggerChannelInterface::class);
		$channel->method('error')->willReturnCallback(function (string $message): void {
			$this->logged[] = [LogLevel::ERROR, $message];
		});
		$factory = $this->createMock(LoggerChannelFactoryInterface::class);
		$factory->method('get')->willReturn($channel);
		$container = new ContainerBuilder();
		$container->set('logger.factory', $factory);
		\Drupal::setContainer($container);
	}

	protected function tearDown(): void
	{
		\Drupal::unsetContainer();
	}

	public function testAFailedReadIsLoggedAndStillThrown(): void
	{
		$select = new class {
			public function getTables(): array
			{
				return [];
			}

			public function execute(): never
			{
				throw new \RuntimeException('no such table: history');
			}
		};

		$this->assertFailsAndLogs($select, false);
	}

	public function testAFailedWriteIsLoggedAndStillThrown(): void
	{
		$insert = new class {
			public function execute(): never
			{
				throw new \RuntimeException('no such table: history');
			}
		};

		$this->assertFailsAndLogs($insert, true);
	}

	private function assertFailsAndLogs(object $builder, bool $write): void
	{
		try {
			(new TrackedQuery($builder, 'history', $write))->execute();
			self::fail('the failure was swallowed');
		} catch (\RuntimeException $e) {
			self::assertSame('no such table: history', $e->getMessage());
		}
		self::assertSame([[LogLevel::ERROR, 'no such table: history']], $this->logged);
	}
}

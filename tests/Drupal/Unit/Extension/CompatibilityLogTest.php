<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupal\Component\Datetime\Time;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupflare\Anachron\Drupal\Extension\CompatibilityLog;
use Drupflare\Anachron\Drupal\Switches;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CompatibilityLogTest extends TestCase
{
	/**
	 * @var list<array{mixed, string, array<string, mixed>}>
	 */
	private array $logged = [];

	protected function setUp(): void
	{
		CompatibilityRecord::reset();
		CompatibilityLog::forget();
		unset($GLOBALS['conf'][Switches::LOG_COMPATIBILITY]);
		$this->logged = [];
		$this->boot(new MemoryBackend(new Time()));
		CompatibilityLog::listen();
	}

	protected function tearDown(): void
	{
		CompatibilityRecord::listen(null);
		unset($GLOBALS['conf'][Switches::LOG_COMPATIBILITY]);
		\Drupal::unsetContainer();
	}

	public function testARefusalIsLoggedAtNoticeLevelByDefault(): void
	{
		CompatibilityRecord::note('menu_link_save', CompatibilityRecord::REFUSED, 'wildcard path');

		self::assertSame(
			[
				[
					'notice',
					'@outcome by @shim: @detail',
					[
						'@outcome' => 'refused',
						'@shim' => 'menu_link_save',
						'@detail' => 'wildcard path',
					],
				],
			],
			$this->logged,
		);
	}

	public function testChangedAndPreservedOutcomesAreNotLoggedByDefault(): void
	{
		CompatibilityRecord::note('a', CompatibilityRecord::CHANGED, 'x');
		CompatibilityRecord::note('b', CompatibilityRecord::PRESERVED, 'y');

		self::assertSame([], $this->logged);
		self::assertCount(2, CompatibilityRecord::all());
	}

	public function testAllLogsEveryOutcomeAndDebugIsTheLevelOfTheQuietOnes(): void
	{
		$GLOBALS['conf'][Switches::LOG_COMPATIBILITY] = 'all';

		CompatibilityRecord::note('a', CompatibilityRecord::CHANGED, 'x');
		CompatibilityRecord::note('b', CompatibilityRecord::REFUSED, 'y');

		self::assertSame(['debug', 'notice'], array_column($this->logged, 0));
	}

	public function testOffLogsNothing(): void
	{
		$GLOBALS['conf'][Switches::LOG_COMPATIBILITY] = 'off';

		CompatibilityRecord::note('a', CompatibilityRecord::REFUSED, 'x');

		self::assertSame([], $this->logged);
	}

	public function testTheSameOutcomeIsLoggedOnce(): void
	{
		CompatibilityRecord::note('a', CompatibilityRecord::REFUSED, 'x');
		CompatibilityRecord::note('a', CompatibilityRecord::REFUSED, 'x');
		CompatibilityRecord::note('a', CompatibilityRecord::REFUSED, 'y');

		self::assertCount(2, $this->logged);
	}

	public function testANewProcessDoesNotLogWhatTheCacheRemembers(): void
	{
		$cache = new MemoryBackend(new Time());
		$this->boot($cache);
		CompatibilityRecord::note('a', CompatibilityRecord::REFUSED, 'x');
		CompatibilityLog::forget();
		CompatibilityRecord::note('a', CompatibilityRecord::REFUSED, 'x');

		self::assertCount(1, $this->logged);
	}

	public function testNothingIsLoggedBeforeTheContainerExists(): void
	{
		\Drupal::unsetContainer();

		CompatibilityRecord::note('early', CompatibilityRecord::REFUSED);

		self::assertSame([], $this->logged);
		self::assertCount(1, CompatibilityRecord::all());
	}

	private function boot(MemoryBackend $cache): void
	{
		$channel = $this->createMock(LoggerInterface::class);
		$channel
			->method('log')
			->willReturnCallback(function ($level, string $message, array $context): void {
				$this->logged[] = [$level, $message, $context];
			});
		$factory = $this->createMock(LoggerChannelFactoryInterface::class);
		$factory
			->method('get')
			->willReturnCallback(fn(string $name) => $name === 'anachron' ? $channel : null);
		$container = new ContainerBuilder();
		$container->set('logger.factory', $factory);
		$container->set('cache.default', $cache);
		\Drupal::setContainer($container);
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Queue;

use Drupflare\Anachron\Drupal\Queue\LegacyQueueWorker;
use PHPUnit\Framework\TestCase;

final class LegacyQueueWorkerTest extends TestCase
{
	public static mixed $received = null;

	public static function record(mixed $item): void
	{
		self::$received = $item;
	}

	public function testProcessItemCallsTheWorkerCallbackWithTheData(): void
	{
		$worker = new LegacyQueueWorker([], 'queue', [
			'worker callback' => [self::class, 'record'],
		]);
		$worker->processItem('item');
		self::assertSame('item', self::$received);
	}

	public function testADefinitionTakesTheDrupalSevenTimeOrFifteenSeconds(): void
	{
		$definitions = [];
		LegacyQueueWorker::addDefinitions(
			$definitions,
			[
				'timed' => ['worker callback' => 'worker', 'time' => 30],
				'untimed' => ['worker callback' => 'worker'],
			],
			['timed' => 'legacy_module'],
		);
		self::assertSame(30, $definitions['timed']['cron']['time']);
		self::assertSame(15, $definitions['untimed']['cron']['time']);
		self::assertSame('legacy_module', $definitions['timed']['provider']);
		self::assertArrayNotHasKey('provider', $definitions['untimed']);
		self::assertSame(LegacyQueueWorker::class, $definitions['timed']['class']);
	}

	public function testADrupalElevenWorkerWithTheSameNameIsKept(): void
	{
		$existing = ['queue' => ['id' => 'queue', 'class' => 'Drupal11Worker']];
		LegacyQueueWorker::addDefinitions(
			$existing,
			['queue' => ['worker callback' => 'worker']],
			['queue' => 'legacy_module'],
		);
		self::assertSame('Drupal11Worker', $existing['queue']['class']);
	}

	public function testAQueueWithoutAWorkerCallbackIsSkipped(): void
	{
		$definitions = [];
		LegacyQueueWorker::addDefinitions($definitions, ['broken' => ['time' => 5]], []);
		self::assertSame([], $definitions);
	}
}

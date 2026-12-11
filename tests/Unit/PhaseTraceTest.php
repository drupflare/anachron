<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit;

use Drupflare\Anachron\Php\PhaseTrace;
use PHPUnit\Framework\TestCase;

final class PhaseTraceTest extends TestCase
{
	protected function tearDown(): void
	{
		PhaseTrace::disable();
	}

	public function testNothingIsWrittenAndTheResultPassesThroughWhileOff(): void
	{
		self::assertFalse(PhaseTrace::enabled());
		self::assertSame(7, PhaseTrace::around('x', static fn(): int => 7, true));
	}

	public function testAnAnnouncedPhaseWritesALineBeforeAndAfter(): void
	{
		$lines = [];
		PhaseTrace::enable(static function (string $line) use (&$lines): void {
			$lines[] = $line;
		});

		$result = PhaseTrace::around(
			'rebuild',
			static function () use (&$lines): string {
				self::assertCount(1, $lines);
				return 'done';
			},
			true,
		);

		self::assertSame('done', $result);
		self::assertCount(2, $lines);
		self::assertStringStartsWith('begin rebuild usage=', $lines[0]);
		self::assertMatchesRegularExpression(
			'/^end rebuild \d+ms mem[+-]\d+ usage=\d+ peak=\d+$/',
			$lines[1],
		);
	}

	public function testACallWritesOnlyInsideAnOpenWindow(): void
	{
		$lines = [];
		PhaseTrace::enable(static function (string $line) use (&$lines): void {
			$lines[] = $line;
		});

		PhaseTrace::call('module_implements menu');
		PhaseTrace::window(true);
		PhaseTrace::call('module_implements ctools_plugin_api');
		PhaseTrace::window(false);
		PhaseTrace::call('module_implements form_alter');

		self::assertSame(['module_implements ctools_plugin_api'], $lines);
	}

	public function testANoteWritesWheneverTracingIsOn(): void
	{
		$lines = [];
		PhaseTrace::note('ignored while off');
		PhaseTrace::enable(static function (string $line) use (&$lines): void {
			$lines[] = $line;
		});

		PhaseTrace::note('persisted: hit');

		self::assertSame(['persisted: hit'], $lines);
	}

	public function testAQuickSmallPhaseWritesNothing(): void
	{
		$lines = [];
		PhaseTrace::enable(static function (string $line) use (&$lines): void {
			$lines[] = $line;
		});

		PhaseTrace::around('quick', static fn(): int => 1);

		self::assertSame([], $lines);
	}

	public function testAPhaseThatGrowsMemoryOrThrowsStillWritesItsEnd(): void
	{
		$lines = [];
		PhaseTrace::enable(static function (string $line) use (&$lines): void {
			$lines[] = $line;
		});

		$grown = null;
		PhaseTrace::around('big', static function () use (&$grown): void {
			$grown = str_repeat('x', 2 * 1048576);
		});
		self::assertCount(1, $lines);
		self::assertStringStartsWith('end big ', $lines[0]);

		try {
			PhaseTrace::around(
				'boom',
				static function (): void {
					throw new \RuntimeException('no');
				},
				true,
			);
		} catch (\RuntimeException) {
		}
		self::assertStringStartsWith('end boom ', end($lines));
	}

	public function testTheLineCountIsCapped(): void
	{
		$lines = [];
		PhaseTrace::enable(static function (string $line) use (&$lines): void {
			$lines[] = $line;
		});

		for ($i = 0; $i < 700; $i++) {
			PhaseTrace::around('p', static fn(): int => 1, true);
		}

		self::assertCount(1201, $lines);
		self::assertSame('trace line limit reached', end($lines));
	}
}

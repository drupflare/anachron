<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Php;

use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\TestCase;

final class CompatibilityRecordTest extends TestCase
{
	protected function setUp(): void
	{
		CompatibilityRecord::reset();
		CompatibilityRecord::listen(null);
	}

	protected function tearDown(): void
	{
		CompatibilityRecord::listen(null);
	}

	public function testAListenerReceivesEachEntryAsItIsRecorded(): void
	{
		$heard = [];
		CompatibilityRecord::listen(function (array $entry) use (&$heard): void {
			$heard[] = $entry;
		});

		CompatibilityRecord::note(
			'menu_link_save',
			CompatibilityRecord::CHANGED,
			'kept the weight',
		);

		self::assertSame(
			[['shim' => 'menu_link_save', 'outcome' => 'changed', 'detail' => 'kept the weight']],
			$heard,
		);
		self::assertCount(1, CompatibilityRecord::all());
	}

	public function testNullStopsTheListener(): void
	{
		$count = 0;
		CompatibilityRecord::listen(function () use (&$count): void {
			$count++;
		});
		CompatibilityRecord::listen(null);

		CompatibilityRecord::note('a', CompatibilityRecord::PRESERVED);

		self::assertSame(0, $count);
	}

	public function testAListenerThatRecordsAShimDoesNotCallItself(): void
	{
		$count = 0;
		CompatibilityRecord::listen(function () use (&$count): void {
			$count++;
			CompatibilityRecord::note('inner', CompatibilityRecord::PRESERVED);
		});

		CompatibilityRecord::note('outer', CompatibilityRecord::PRESERVED);

		self::assertSame(1, $count);
		self::assertSame(['outer', 'inner'], array_column(CompatibilityRecord::all(), 'shim'));
	}

	public function testALaterEntryIsHeardAfterAListenerThatThrew(): void
	{
		$count = 0;
		CompatibilityRecord::listen(function () use (&$count): void {
			$count++;
			throw new \RuntimeException('boom');
		});

		try {
			CompatibilityRecord::note('a', CompatibilityRecord::PRESERVED);
		} catch (\RuntimeException) {
		}
		try {
			CompatibilityRecord::note('b', CompatibilityRecord::PRESERVED);
		} catch (\RuntimeException) {
		}

		self::assertSame(2, $count);
	}
}

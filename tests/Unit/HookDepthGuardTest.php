<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit;

use Drupflare\Anachron\Drupal\Extension\HookDepthGuard;
use PHPUnit\Framework\TestCase;

final class HookDepthGuardTest extends TestCase
{
	protected function setUp(): void
	{
		HookDepthGuard::reset();
	}

	protected function tearDown(): void
	{
		HookDepthGuard::reset();
	}

	public function testCallsThatEndAreForgotten(): void
	{
		for ($i = 0; $i < 500; $i++) {
			HookDepthGuard::enter('invoke_all menu');
			HookDepthGuard::leave();
		}

		$this->expectNotToPerformAssertions();
	}

	public function testADistinctChainUpToTheDepthLimitIsAllowed(): void
	{
		for ($i = 0; $i < HookDepthGuard::MAX_DEPTH; $i++) {
			HookDepthGuard::enter("call $i");
		}

		$this->expectNotToPerformAssertions();
	}

	public function testOneCallNestedPastTheRepeatLimitThrowsWithTheCallsAndFrames(): void
	{
		try {
			for ($i = 0; $i < 200; $i++) {
				HookDepthGuard::enter('alter ctools_plugin_pre');
			}
			self::fail('no exception');
		} catch (\LogicException $e) {
			self::assertStringContainsString('(alter ctools_plugin_pre x9)', $e->getMessage());
			self::assertStringContainsString('frames: ', $e->getMessage());
			self::assertStringContainsString('HookDepthGuardTest.php', $e->getMessage());
		}
	}

	public function testAChainOfDistinctCallsThrowsPastTheDepthLimit(): void
	{
		try {
			for ($i = 0; $i <= HookDepthGuard::MAX_DEPTH; $i++) {
				HookDepthGuard::enter("call $i");
			}
			self::fail('no exception');
		} catch (\LogicException $e) {
			self::assertStringContainsString('call 63 > call 64', $e->getMessage());
		}
	}

	public function testItIsUsableAgainAfterAThrow(): void
	{
		try {
			for ($i = 0; $i <= HookDepthGuard::MAX_REPEAT; $i++) {
				HookDepthGuard::enter('x');
			}
		} catch (\LogicException) {
		}
		HookDepthGuard::enter('y');
		HookDepthGuard::leave();

		$this->expectNotToPerformAssertions();
	}
}

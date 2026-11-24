<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Extension;

use Drupal\Core\Access\AccessResultAllowed;
use Drupal\Core\Access\AccessResultForbidden;
use Drupal\Core\Access\AccessResultNeutral;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class AccessHookTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user'];

	protected static function getTestModules(): array
	{
		return ['access_hook_example'];
	}

	private function fire(string $hook, string $operation): array
	{
		return \Drupal::moduleHandler()->invokeAll($hook, [
			new \stdClass(),
			$operation,
			\Drupal::currentUser(),
		]);
	}

	public function testAHelperThatSharesTheEntityAccessNameReadsAsNoOpinion(): void
	{
		$results = $this->fire('entity_access', 'view');

		self::assertCount(1, $results);
		self::assertInstanceOf(AccessResultNeutral::class, $results[0]);
	}

	public function testDrupalSevenNodeAccessStringsMapToAccessResults(): void
	{
		self::assertInstanceOf(AccessResultForbidden::class, $this->fire('node_access', 'view')[0]);
		self::assertInstanceOf(AccessResultAllowed::class, $this->fire('node_access', 'update')[0]);
		self::assertInstanceOf(AccessResultNeutral::class, $this->fire('node_access', 'delete')[0]);
	}

	public function testAnUnknownResultTypeIsNoOpinionAndRecorded(): void
	{
		CompatibilityRecord::reset();
		$result = $this->fire('node_access', 'create')[0];

		self::assertInstanceOf(AccessResultNeutral::class, $result);
		self::assertSame(
			'a node_access result of type bool read as no opinion',
			array_column(CompatibilityRecord::all(), 'detail', 'shim')['entity access hook'],
		);
	}

	public function testAHelperNeedingMoreArgumentsIsSkippedAndRecorded(): void
	{
		CompatibilityRecord::reset();
		$this->fire('user_access', 'view');

		self::assertSame(
			'access_hook_example_user_access skipped: it needs more arguments than user_access passes',
			array_column(CompatibilityRecord::all(), 'detail', 'shim')['entity access hook'],
		);
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupal\Core\KeyValueStore\KeyValueMemoryFactory;
use Drupflare\Anachron\Drupal\Extension\LegacyUpdateHookRegistry;
use Drupflare\Anachron\Drupal\Switches;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegacyUpdateHookRegistryTest extends TestCase
{
	public static function setUpBeforeClass(): void
	{
		require_once __DIR__ . '/../../../fixtures/equivalent-updates/anachron_eqtest.install';
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['conf'][Switches::IGNORE_NEWER_EQUIVALENT_UPDATES]);
	}

	/**
	 * @param array<int, array{ran_update: int, future_version_string: string}> $records
	 */
	#[DataProvider('recordsProvider')]
	public function testEquivalentRecordsAfterTheSwitch(
		bool $switch,
		array $records,
		bool $expectRecords,
		string $module = 'anachron_eqtest',
	): void {
		$GLOBALS['conf'][Switches::IGNORE_NEWER_EQUIVALENT_UPDATES] = $switch;
		$registry = $this->registry($module, $records);
		$all = $registry->getAllEquivalentUpdates();
		$this->assertSame($expectRecords, isset($all[$module]));
		if ($expectRecords) {
			$this->assertSame($records, $all[$module]);
		}
	}

	/**
	 * @return iterable<string, array<int, mixed>>
	 */
	public static function recordsProvider(): iterable
	{
		$newer = [12002 => ['ran_update' => 11501, 'future_version_string' => '12.0.0']];
		$known = [10002 => ['ran_update' => 10001, 'future_version_string' => '10.0.2']];
		yield 'newer minor dropped when the switch is on' => [true, $newer, false];
		yield 'newer minor kept when the switch is off' => [false, $newer, true];
		yield 'record of a known update kept when the switch is on' => [true, $known, true];
		yield 'record of a disabled module kept when the switch is on' => [
			true,
			$newer,
			true,
			'anachron_disabled',
		];
	}

	public function testOnlyTheNewerRecordIsDropped(): void
	{
		$GLOBALS['conf'][Switches::IGNORE_NEWER_EQUIVALENT_UPDATES] = true;
		$records = [
			10002 => ['ran_update' => 10001, 'future_version_string' => '10.0.2'],
			12002 => ['ran_update' => 11501, 'future_version_string' => '12.0.0'],
		];
		$all = $this->registry('anachron_eqtest', $records)->getAllEquivalentUpdates();
		$this->assertSame([10002 => $records[10002]], $all['anachron_eqtest']);
	}

	public function testHostUpdatesAreUnchanged(): void
	{
		$GLOBALS['conf'][Switches::IGNORE_NEWER_EQUIVALENT_UPDATES] = true;
		$registry = $this->registry('anachron_eqtest', [
			12002 => ['ran_update' => 11501, 'future_version_string' => '12.0.0'],
		]);
		$registry->getAllEquivalentUpdates();
		$this->assertSame([10001], $registry->getAvailableUpdates('anachron_eqtest'));
		$this->assertSame(-1, $registry->getInstalledVersion('anachron_eqtest'));
	}

	/**
	 * @param array<int, array{ran_update: int, future_version_string: string}> $records
	 */
	private function registry(string $module, array $records): LegacyUpdateHookRegistry
	{
		$factory = new KeyValueMemoryFactory();
		$factory->get('core.equivalent_updates')->set($module, $records);
		return new LegacyUpdateHookRegistry(
			['system' => true, 'anachron_eqtest' => true],
			$factory,
		);
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\SystemTable;
use PHPUnit\Framework\TestCase;

final class SystemTableDiffTest extends TestCase
{
	private const NONE = ['inserted' => [], 'deleted' => []];

	/**
	 * @return array<string, mixed>
	 */
	private function row(
		string $name,
		int $status,
		int $schema = -1,
		string $type = 'module',
	): array {
		return [
			'filename' => "modules/$name/$name.module",
			'name' => $name,
			'type' => $type,
			'owner' => '',
			'status' => $status,
			'bootstrap' => 0,
			'schema_version' => $schema,
			'weight' => 0,
			'info' => '',
		];
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function core(): array
	{
		return [
			'module:node' => $this->row('node', 1, 7000),
			'module:user' => $this->row('user', 1, 7000),
			'module:comment' => $this->row('comment', 0),
		];
	}

	public function testAQueryMadeWhileTheRowsAreWrittenDoesNotStartAgain(): void
	{
		$syncing = new \ReflectionProperty(
			\Drupflare\Anachron\Drupal\Extension\SystemTable::class,
			'syncing',
		);
		\Drupal::unsetContainer();
		$syncing->setValue(null, true);
		$db = $this->createMock(\Drupal\Core\Database\Connection::class);
		$db->expects(self::never())->method('schema');

		try {
			\Drupflare\Anachron\Drupal\Extension\SystemTable::sync($db);
		} finally {
			$syncing->setValue(null, false);
		}
	}

	public function testNoChangeLeavesStateAndInstallerAlone(): void
	{
		$diff = SystemTable::diff($this->core(), $this->core(), self::NONE);
		self::assertSame(self::NONE, $diff['state']);
		self::assertSame([], $diff['status']);
		self::assertSame([], $diff['schema']);
	}

	public function testAStatusWriteAsksForInstallOrUninstall(): void
	{
		$table = $this->core();
		$table['module:node']['status'] = 0;
		$table['module:comment']['status'] = 1;
		$diff = SystemTable::diff($table, $this->core(), self::NONE);
		self::assertSame(['node' => false, 'comment' => true], $diff['status']);
	}

	public function testASchemaWriteGoesToTheKeyValueStoreAndNotTheInstaller(): void
	{
		$table = $this->core();
		$table['module:node']['schema_version'] = 7100;
		$diff = SystemTable::diff($table, $this->core(), self::NONE);
		self::assertSame(['node' => 7100], $diff['schema']);
		self::assertSame([], $diff['status']);
	}

	public function testAnInsertedRowIsKeptInStateAndNotDeleted(): void
	{
		$table = $this->core();
		$table['module:ghost'] = $this->row('ghost', 1);
		$diff = SystemTable::diff($table, $this->core(), self::NONE);
		self::assertSame(['module:ghost'], array_keys($diff['state']['inserted']));
		self::assertSame([], $diff['state']['deleted']);
	}

	public function testADeletedCoreRowIsRecordedSoTheNextReadDoesNotReturnIt(): void
	{
		$table = $this->core();
		unset($table['module:user']);
		$diff = SystemTable::diff($table, $this->core(), self::NONE);
		self::assertSame(['module:user' => true], $diff['state']['deleted']);
		self::assertSame([], $diff['status']);
	}

	public function testARowDeletedAfterAnInsertIsForgottenAndNotRecordedAsDeleted(): void
	{
		$state = ['inserted' => ['module:ghost' => $this->row('ghost', 1)], 'deleted' => []];
		$diff = SystemTable::diff($this->core(), $this->core(), $state);
		self::assertSame([], $diff['state']['inserted']);
		self::assertSame([], $diff['state']['deleted']);
	}

	public function testARowWrittenBackAfterADeleteIsRestoredFromState(): void
	{
		$state = ['inserted' => [], 'deleted' => ['module:user' => true]];
		$table = $this->core();
		$diff = SystemTable::diff($table, $this->core(), $state);
		self::assertSame([], $diff['state']['deleted']);
		self::assertSame(['module:user'], array_keys($diff['state']['inserted']));
	}

	public function testAGuardedCallRunsOnceAndAReentrantCallIsSkipped(): void
	{
		$inner = 0;
		$outer = SystemTable::runGuarded(static function () use (&$inner): string {
			$skipped = SystemTable::runGuarded(static function () use (&$inner): int {
				return ++$inner;
			});
			self::assertNull($skipped);
			return 'outer';
		});
		self::assertSame('outer', $outer);
		self::assertSame(0, $inner);
		self::assertSame(1, SystemTable::runGuarded(static fn(): int => 1));
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

require_once __DIR__ . '/../../../../../src/Drupal/constants/file.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/ranked.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/form.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/variable.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/theme.php';

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Select;
use Drupal\Core\Database\Schema;
use Drupal\Core\Database\StatementInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class StatisticsModuleTest extends TestCase
{
	protected function tearDown(): void
	{
		\Drupal::unsetContainer();
		parent::tearDown();
	}

	public function testStatisticsGetReadsTheCounterRow(): void
	{
		$statement = $this->createMock(StatementInterface::class);
		$statement
			->method('fetchAssoc')
			->willReturn(['totalcount' => '5', 'daycount' => '2', 'timestamp' => '100']);
		$select = $this->createMock(Select::class);
		$select->method('fields')->willReturnSelf();
		$select->expects($this->once())->method('condition')->with('nid', 7)->willReturnSelf();
		$select->method('execute')->willReturn($statement);
		$this->useDatabase($this->database(tableExists: true, select: $select));

		$this->assertSame(
			['totalcount' => '5', 'daycount' => '2', 'timestamp' => '100'],
			statistics_get(7),
		);
	}

	public function testStatisticsGetReturnsNullForAnInvalidNid(): void
	{
		$this->assertNull(statistics_get(0));
	}

	public function testStatisticsGetReturnsFalseWithoutTheCounterTable(): void
	{
		$this->useDatabase($this->database(tableExists: false));

		$this->assertFalse(statistics_get(3));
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

	private function useDatabase(Connection $database): void
	{
		$this->useServices(['database' => $database]);
	}

	private function database(bool $tableExists, ?Select $select = null): Connection
	{
		$schema = $this->createMock(Schema::class);
		$schema->method('tableExists')->willReturn($tableExists);
		$database = $this->createMock(Connection::class);
		$database->method('schema')->willReturn($schema);
		if ($select !== null) {
			$database->method('select')->willReturn($select);
		}
		return $database;
	}
}

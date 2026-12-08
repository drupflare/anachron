<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit;

use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Database\Query\SelectInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegacyClassNamesTest extends TestCase
{
	/**
	 * @return array<string, array{string}>
	 */
	public static function names(): array
	{
		return array_combine(
			$names = [
				'QueryAlterableInterface',
				'SelectQueryInterface',
				'QueryConditionInterface',
				'QueryExtendableInterface',
				'QueryPlaceholderInterface',
				'DatabaseCondition',
				'DatabaseConnection',
				'DatabaseStatementInterface',
				'DatabaseTransaction',
				'InsertQuery',
				'UpdateQuery',
				'DeleteQuery',
				'MergeQuery',
				'SelectQuery',
				'SelectQueryExtender',
				'PagerDefault',
				'TableSort',
			],
			array_map(static fn(string $name): array => [$name], $names),
		);
	}

	#[DataProvider('names')]
	public function testEachDrupalSevenDatabaseNameResolves(string $name): void
	{
		self::assertTrue(class_exists($name) || interface_exists($name), $name);
	}

	public function testAQueryAlterableTypeHintTakesADrupalElevenSelect(): void
	{
		$take = static fn(\QueryAlterableInterface $query): bool => $query instanceof
			AlterableInterface;

		self::assertTrue($take($this->createStub(SelectInterface::class)));
	}
}

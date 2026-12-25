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
				'DrupalStreamWrapperInterface',
				'DrupalLocalStreamWrapper',
				'DrupalPublicStreamWrapper',
				'DrupalPrivateStreamWrapper',
				'DrupalTemporaryStreamWrapper',
				'Drupal\Component\EventDispatcher\ContainerAwareEventDispatcher',
			],
			array_map(static fn(string $name): array => [$name], $names),
		);
	}

	#[DataProvider('names')]
	public function testEachLegacyNameResolves(string $name): void
	{
		self::assertTrue(class_exists($name) || interface_exists($name), $name);
	}

	public function testAQueryAlterableTypeHintTakesADrupalElevenSelect(): void
	{
		$take = static fn(\QueryAlterableInterface $query): bool => $query instanceof
			AlterableInterface;

		self::assertTrue($take($this->createStub(SelectInterface::class)));
	}

	public function testADrupalSevenLocalStreamWrapperLeavesNoAbstractMethod(): void
	{
		$wrapper = new class extends \DrupalLocalStreamWrapper {
			public function getDirectoryPath()
			{
				return 'sites/default/files';
			}

			public function getExternalUrl()
			{
				return '/files';
			}
		};

		self::assertSame('sites/default/files', $wrapper->getDirectoryPath());
		self::assertInstanceOf(\DrupalStreamWrapperInterface::class, $wrapper);
	}

	public function testADispatcherTypeHintFromDrupalTenTakesTheSymfonyDispatcher(): void
	{
		$take = static fn(
			\Drupal\Component\EventDispatcher\ContainerAwareEventDispatcher $dispatcher,
		): bool => true;

		self::assertTrue($take(new \Symfony\Component\EventDispatcher\EventDispatcher()));
	}

	public function testADrupalSevenCatchOfFieldExceptionCatchesTheCoreOne(): void
	{
		try {
			throw new \Drupal\Core\Field\FieldException('gone');
		} catch (\FieldException $caught) {
			self::assertSame('gone', $caught->getMessage());
		}
	}

	public function testADrupalSevenSearchQueryIsTheCoreSearchQueryOnceSearchIsLoaded(): void
	{
		$src = dirname(__DIR__, 3) . '/vendor/drupal/core/modules/search/src/';
		$loader = static function (string $class) use ($src): void {
			$prefix = 'Drupal\\search\\';
			$file = $src . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
			if (str_starts_with($class, $prefix) && is_file($file)) {
				require $file;
			}
		};
		spl_autoload_register($loader);
		try {
			self::assertTrue(class_exists('SearchQuery'));
			self::assertSame(
				\Drupal\search\SearchQuery::class,
				(new \ReflectionClass('SearchQuery'))->getName(),
			);
		} finally {
			spl_autoload_unregister($loader);
		}
	}
}

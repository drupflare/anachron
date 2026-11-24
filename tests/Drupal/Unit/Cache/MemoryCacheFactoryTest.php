<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Cache;

use ArgumentCountError;
use Drupal\Component\Datetime\Time;
use Drupal\Core\Cache\MemoryCache\MemoryCache;
use Drupal\group\CoreFix\Cache\MemoryCacheFactory as GroupMemoryCacheFactory;
use Drupflare\Anachron\Drupal\Cache\MemoryCacheFactory;
use Drupflare\Anachron\Drupal\DependencyInjection\Compiler\MemoryCacheFactoryPass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

final class MemoryCacheFactoryTest extends TestCase
{
	public function testTheCoreClassNeedsTheTimeServiceThatGroupsFactoryOmits(): void
	{
		$this->expectException(ArgumentCountError::class);
		new MemoryCache();
	}

	public function testABinHoldsWhatIsSetAndIsTheSameObjectOnTheNextGet(): void
	{
		$factory = new MemoryCacheFactory(new Time());
		$bin = $factory->get('group_permission');
		$bin->set('a', ['value' => 1]);
		self::assertInstanceOf(MemoryCache::class, $bin);
		self::assertSame($bin, $factory->get('group_permission'));
		self::assertSame(['value' => 1], $factory->get('group_permission')->get('a')->data);
	}

	public function testBinsOfDifferentNamesDoNotShareEntries(): void
	{
		$factory = new MemoryCacheFactory(new Time());
		$factory->get('one')->set('a', 1);
		self::assertFalse($factory->get('two')->get('a'));
	}

	public function testThePassPointsGroupsFactoryAtTheTimeAwareOne(): void
	{
		$container = new ContainerBuilder();
		$container->register('datetime.time', Time::class);
		$container
			->register('cache.backend.corefix_memory_no_serialize', GroupMemoryCacheFactory::class)
			->setPublic(true);
		$container->register('other', stdClass::class);
		(new MemoryCacheFactoryPass())->process($container);

		$definition = $container->getDefinition('cache.backend.corefix_memory_no_serialize');
		self::assertSame(MemoryCacheFactory::class, $definition->getClass());
		self::assertEquals([new Reference('datetime.time')], $definition->getArguments());
		self::assertSame(stdClass::class, $container->getDefinition('other')->getClass());
		$container->compile();
		$factory = $container->get('cache.backend.corefix_memory_no_serialize');
		self::assertInstanceOf(MemoryCacheFactory::class, $factory);
		self::assertInstanceOf(MemoryCache::class, $factory->get('bin'));
	}

	public function testThePassLeavesAnotherFactoryAlone(): void
	{
		$container = new ContainerBuilder();
		$own = new Definition(stdClass::class);
		$own->setArguments(['kept']);
		$container->setDefinition('cache.backend.mine', $own);
		(new MemoryCacheFactoryPass())->process($container);
		self::assertSame(
			stdClass::class,
			$container->getDefinition('cache.backend.mine')->getClass(),
		);
		self::assertSame(['kept'], $container->getDefinition('cache.backend.mine')->getArguments());
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Cache;

use Drupal\Core\Database\Query\SelectInterface;
use Drupflare\Anachron\Drupal\Cache\LegacyCondition;
use Drupflare\Anachron\Drupal\Cache\TrackedQuery;
use PHPUnit\Framework\TestCase;

final class LegacyConditionTest extends TestCase
{
	public function testAnArrayWithNoOperatorIsAnInCondition(): void
	{
		$group = new LegacyCondition('AND');
		$group->condition('t.type', ['addIndex', 'removeIndex']);
		$group->condition('t.id', ['one']);

		$conditions = $group->conditions();
		self::assertSame('IN', $conditions[0]['operator']);
		self::assertSame('IN', $conditions[1]['operator']);
	}

	public function testAScalarAndAnExplicitOperatorAreKept(): void
	{
		$group = new LegacyCondition('OR');
		$group->condition('a', 1);
		$group->condition('b', ['x', 'y'], 'NOT IN');

		$conditions = $group->conditions();
		self::assertSame('=', $conditions[0]['operator']);
		self::assertSame('NOT IN', $conditions[1]['operator']);
	}

	public function testASelectWrapperGivesAnArrayConditionTheInOperator(): void
	{
		$select = $this->createMock(SelectInterface::class);
		$select
			->expects($this->once())
			->method('condition')
			->with('nid', [1, 2], 'IN');

		(new TrackedQuery($select, 'node', false))->condition('nid', [1, 2]);
	}

	public function testAWrappedSelectCastsToTheSqlItWraps(): void
	{
		$select = $this->createStub(SelectInterface::class);
		$select->method('__toString')->willReturn('SELECT 1');

		self::assertSame('SELECT 1', (string) new TrackedQuery($select, 'node', false));
	}

	public function testAConditionGroupFromASelectWrapperReadsArraysAsIn(): void
	{
		$select = $this->createStub(SelectInterface::class);

		$group = (new TrackedQuery($select, 'node', false))->orConditionGroup();
		$group->condition('nid', [1, 2]);

		self::assertInstanceOf(LegacyCondition::class, $group);
		self::assertSame('IN', $group->conditions()[0]['operator']);
	}
}

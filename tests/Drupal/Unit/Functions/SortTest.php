<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions;

use PHPUnit\Framework\TestCase;

final class SortTest extends TestCase
{
	public function testWeightOrdersByTheWeightKeyAndTreatsAMissingOneAsZero(): void
	{
		$items = ['c' => ['weight' => 5], 'a' => ['weight' => -1], 'b' => [], 'd' => 'text'];
		uasort($items, 'drupal_sort_weight');

		self::assertSame(['a', 'b', 'd', 'c'], array_keys($items));
	}

	public function testWeightIgnoresTheRenderKey(): void
	{
		self::assertSame(0, drupal_sort_weight(['#weight' => 9], ['#weight' => -9]));
	}

	public function testTitleOrdersIgnoringCase(): void
	{
		$items = [['title' => 'beta'], ['title' => 'Alpha'], ['title' => 'Gamma']];
		uasort($items, 'drupal_sort_title');

		self::assertSame([1, 0, 2], array_keys($items));
	}
}

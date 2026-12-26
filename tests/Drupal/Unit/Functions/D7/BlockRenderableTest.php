<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../../src/Drupal/functions/d7/modules/block.php';

final class BlockRenderableTest extends TestCase
{
	public function testRenderedBlocksBecomeAWeightedRenderArray(): void
	{
		$build = _block_get_renderable_array([
			'a' => (object) ['content' => 'one'],
			'b' => (object) ['content' => ['#markup' => 'two']],
		]);

		self::assertSame('one', $build['a']['#markup']);
		self::assertSame('two', $build['b']['#markup']);
		self::assertSame([1, 2], [$build['a']['#weight'], $build['b']['#weight']]);
	}
}

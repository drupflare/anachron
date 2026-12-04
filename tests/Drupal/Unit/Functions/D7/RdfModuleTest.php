<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use PHPUnit\Framework\TestCase;

final class RdfModuleTest extends TestCase
{
	public function testRdfaAttributesApplyCallbackToProperty(): void
	{
		$mapping = ['type' => 'property', 'predicates' => ['dc:title'], 'callback' => 'strtoupper'];
		self::assertSame(
			['property' => ['dc:title'], 'content' => 'ABC'],
			rdf_rdfa_attributes($mapping, 'abc'),
		);
		self::assertSame(
			['rel' => ['x']],
			rdf_rdfa_attributes(['type' => 'rel', 'predicates' => ['x']]),
		);
		self::assertNull(rdf_rdfa_attributes(['type' => 'unknown', 'predicates' => []]));
	}
}

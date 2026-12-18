<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\LegacyDisplayRewriter;
use PHPUnit\Framework\TestCase;

final class LegacyDisplayRewriterTest extends TestCase
{
	public function testAHiddenTypeBecomesAHiddenRegionInBothArraySyntaxes(): void
	{
		$code =
			"<?php\n\$a->setDisplayOptions('form', array(\n  'type' => 'hidden',\n))\n  ->setDisplayOptions(\"view\", ['type' => 'hidden', 'weight' => 3]);\n";

		$out = (new LegacyDisplayRewriter())->rewrite($code);

		self::assertSame(
			"<?php\n\$a->setDisplayOptions('form', array(\n  'region' => 'hidden',\n))\n  ->setDisplayOptions(\"view\", ['region' => 'hidden', 'weight' => 3]);\n",
			$out,
		);
		self::assertSame(substr_count($code, "\n"), substr_count($out, "\n"));
	}

	public function testOtherTypesAndOtherCallsAreLeftAlone(): void
	{
		$code =
			"<?php\n\$a->setDisplayOptions('form', ['type' => 'string_textfield']);\n\$b->setSetting('type', 'hidden');\n\$c->setDisplayOptions('form', ['settings' => ['x' => 1], 'type' => 'hidden']);\n";

		self::assertSame($code, (new LegacyDisplayRewriter())->rewrite($code));
	}
}

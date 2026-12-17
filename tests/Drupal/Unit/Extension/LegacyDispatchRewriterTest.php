<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\LegacyDispatchRewriter;
use PHPUnit\Framework\TestCase;

final class LegacyDispatchRewriterTest extends TestCase
{
	public function testAStringEventNameFirstIsSwappedWithTheEvent(): void
	{
		self::assertSame(
			"<?php\n\$this->eventDispatcher->dispatch(\$event, 'advagg.css_pre_alter');\n",
			(new LegacyDispatchRewriter())->rewrite(
				"<?php\n\$this->eventDispatcher->dispatch('advagg.css_pre_alter', \$event);\n",
			),
		);
	}

	public function testAClassConstantFirstIsSwapped(): void
	{
		self::assertSame(
			"<?php\n\$d->dispatch(\$e, \\Foo\\Bar::BAZ);\n" .
				"\$d->dispatch(\$e, self::X);\n" .
				"\$d->dispatch(\$e, static::X);\n",
			(new LegacyDispatchRewriter())->rewrite(
				"<?php\n\$d->dispatch(\\Foo\\Bar::BAZ, \$e);\n" .
					"\$d->dispatch(self::X, \$e);\n" .
					"\$d->dispatch(static::X, \$e);\n",
			),
		);
	}

	public function testANestedParenthesesOrBracesInTheSecondArgumentMoveWhole(): void
	{
		self::assertSame(
			"<?php\n" .
				"\$d->dispatch(new Foo(1, 2), 'a');\n" .
				"\$d->dispatch(array(1, 2), 'a');\n" .
				"\$d->dispatch(function (\$x) { return f(\$x, 2); }, 'a');\n",
			(new LegacyDispatchRewriter())->rewrite(
				"<?php\n" .
					"\$d->dispatch('a', new Foo(1, 2));\n" .
					"\$d->dispatch('a', array(1, 2));\n" .
					"\$d->dispatch('a', function (\$x) { return f(\$x, 2); });\n",
			),
		);
	}

	public function testTheAlreadyCorrectOrderAndOtherArgumentCountsAreLeftAlone(): void
	{
		$code =
			"<?php\n" .
			"\$d->dispatch(\$event, 'a');\n" .
			"\$d->dispatch(\$event);\n" .
			"\$d->dispatch('a');\n" .
			"\$d->dispatch('a', \$b, \$c);\n" .
			"\$d->dispatch();\n";

		self::assertSame($code, (new LegacyDispatchRewriter())->rewrite($code));
	}

	public function testAVariableOrCallFirstArgumentIsLeftAlone(): void
	{
		$code =
			"<?php\n" .
			"\$d->dispatch(\$name, \$event);\n" .
			"\$d->dispatch(getName(), \$event);\n" .
			"\$d->dispatch(\$this->name, \$event);\n";

		self::assertSame($code, (new LegacyDispatchRewriter())->rewrite($code));
	}

	public function testANullSecondArgumentIsLeftAlone(): void
	{
		$code = "<?php\n\$d->dispatch('a', null);\n\$d->dispatch('a', NULL);\n";

		self::assertSame($code, (new LegacyDispatchRewriter())->rewrite($code));
	}

	public function testANullsafeArrowAndAnUppercaseNameAreSwapped(): void
	{
		self::assertSame(
			"<?php\n\$d?->dispatch(\$e, 'a');\n\$d->Dispatch(\$e, 'a');\n",
			(new LegacyDispatchRewriter())->rewrite(
				"<?php\n\$d?->dispatch('a', \$e);\n\$d->Dispatch('a', \$e);\n",
			),
		);
	}

	public function testAFunctionCallAndTextInStringsAndCommentsAreLeftAlone(): void
	{
		$code =
			"<?php\n" .
			"dispatch('a', \$e);\n" .
			"\$s = \"\$d->dispatch('a', \$e)\";\n" .
			"// \$d->dispatch('a', \$e)\n" .
			"/* \$d->dispatch('a', \$e) */\n";

		self::assertSame($code, (new LegacyDispatchRewriter())->rewrite($code));
	}

	public function testEachMatchingCallInAFileIsSwapped(): void
	{
		self::assertSame(
			"<?php\n\$d->dispatch(\$x, 'a');\n\$d->dispatch(\$y, 'b');\n",
			(new LegacyDispatchRewriter())->rewrite(
				"<?php\n\$d->dispatch('a', \$x);\n\$d->dispatch('b', \$y);\n",
			),
		);
	}

	public function testAMultiLineCallKeepsItsNewlinesInTheSamePlaces(): void
	{
		$code = "<?php\n\$d->dispatch(\n\t'advagg.css_pre_alter',\n\t\$event\n);\n\$x = 1;\n";
		$rewritten = (new LegacyDispatchRewriter())->rewrite($code);

		self::assertSame(
			"<?php\n\$d->dispatch(\n\t\$event,\n\t'advagg.css_pre_alter'\n);\n\$x = 1;\n",
			$rewritten,
		);
		self::assertSame(substr_count($code, "\n"), substr_count($rewritten, "\n"));
	}

	public function testADispatchInsideTheSecondArgumentWaitsForASecondRun(): void
	{
		$rewriter = new LegacyDispatchRewriter();
		$once = $rewriter->rewrite("<?php\n\$d->dispatch('a', \$d->dispatch('b', \$x));\n");

		self::assertSame("<?php\n\$d->dispatch(\$d->dispatch('b', \$x), 'a');\n", $once);
		self::assertSame(
			"<?php\n\$d->dispatch(\$d->dispatch(\$x, 'b'), 'a');\n",
			$rewriter->rewrite($once),
		);
	}

	public function testEveryRewrittenSourceCompiles(): void
	{
		$rewriter = new LegacyDispatchRewriter();
		$sources = [
			"<?php\n\$d->dispatch('advagg.css_pre_alter', \$event);\n",
			"<?php\n\$d->dispatch(\\Foo\\Bar::BAZ, new Foo(1, 2));\n",
			"<?php\n\$d->dispatch(\n\t'a',\n\tfunction (\$x) { return \$x; }\n);\n",
		];
		foreach ($sources as $source) {
			self::assertSame(0, $this->lint($rewriter->rewrite($source)));
		}
	}

	private function lint(string $code): int
	{
		$file = tempnam(sys_get_temp_dir(), 'anachron-dispatch-');
		file_put_contents($file, $code);
		exec(
			escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1',
			$output,
			$status,
		);
		unlink($file);
		return $status;
	}
}

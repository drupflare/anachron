<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Joomla;

use Drupflare\Anachron\Joomla\Rewrite\CallRewriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CallRewriterTest extends TestCase
{
	private const HELPER = '\\Drupflare\\Anachron\\Joomla\\Calls::';

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function cases(): array
	{
		$helper = self::HELPER;

		return [
			'a variable receiver' => [
				'<?php $db->query($sql);',
				"<?php {$helper}query(\$db, \$sql);",
			],
			'no arguments' => ['<?php $db->getErrorNum();', "<?php {$helper}getErrorNum(\$db);"],
			'a property chain' => [
				'<?php $this->db->query($x);',
				"<?php {$helper}query(\$this->db, \$x);",
			],
			'a static call receiver' => [
				'<?php JFactory::getDbo()->query($q);',
				"<?php {$helper}query(JFactory::getDbo(), \$q);",
			],
			'a static property receiver' => [
				'<?php static::$db->nameQuote($n);',
				"<?php {$helper}nameQuote(static::\$db, \$n);",
			],
			'an index receiver' => [
				'<?php $rows[0]->getEscaped($v);',
				"<?php {$helper}getEscaped(\$rows[0], \$v);",
			],
			'a function call receiver' => [
				'<?php getDb()->query();',
				"<?php {$helper}query(getDb());",
			],
			'a parenthesised receiver' => [
				'<?php (new Foo)->query();',
				"<?php {$helper}query((new Foo));",
			],
			'an upper case name' => ['<?php $db->QUERY($x);', "<?php {$helper}query(\$db, \$x);"],
			'nested calls' => [
				'<?php $a->query()->getErrorNum();',
				"<?php {$helper}getErrorNum({$helper}query(\$a));",
			],
			'a call after a statement keyword' => [
				'<?php if ($x) $db->query();',
				"<?php if (\$x) {$helper}query(\$db);",
			],
			'a spread argument' => [
				'<?php $db->query(...$args);',
				"<?php {$helper}query(\$db, ...\$args);",
			],
			'a named argument' => [
				'<?php $db->query(sql: $x);',
				"<?php {$helper}query(\$db, sql: \$x);",
			],
			'a call on a bare this stays' => ['<?php $this->query($x);', '<?php $this->query($x);'],
			'a call that opens a string brace stays' => [
				'<?php $s = "{$db->getEscaped($v)}";',
				'<?php $s = "{$db->getEscaped($v)}";',
			],
			'a call inside a string brace is rewritten' => [
				'<?php $s = "{$a->b($db->query())}";',
				"<?php \$s = \"{\$a->b({$helper}query(\$db))}\";",
			],
			'a nullsafe call stays' => ['<?php $db?->query($x);', '<?php $db?->query($x);'],
			'a first-class callable stays' => [
				'<?php $f = $db->query(...);',
				'<?php $f = $db->query(...);',
			],
			'a chain after new stays' => ['<?php new Foo()->query();', '<?php new Foo()->query();'],
			'an execute call stays' => ['<?php $db->execute();', '<?php $db->execute();'],
			'a declaration stays' => [
				'<?php class A { public function query($x) {} }',
				'<?php class A { public function query($x) {} }',
			],
			'a single-quoted string stays' => [
				"<?php \$s = '\$db->query(\$x)';",
				"<?php \$s = '\$db->query(\$x)';",
			],
			'a comment stays' => ['<?php // $db->query($x)', '<?php // $db->query($x)'],
			'a string that ends in an open paren is not code' => [
				'<?php $s = "$db->query(" . $x->query($y);',
				"<?php \$s = \"\$db->query(\" . {$helper}query(\$x, \$y);",
			],
			'a name that is not removed stays' => [
				'<?php $db->quoteName($n);',
				'<?php $db->quoteName($n);',
			],
		];
	}

	#[DataProvider('cases')]
	public function testRewritesTheRemovedCalls(string $source, string $expected): void
	{
		self::assertSame($expected, (new CallRewriter())->rewrite($source));
	}

	public function testKeepsTheLineCountWhenTheCallSpansLines(): void
	{
		$source = "<?php\n\$db\n\t->query(\n\t\$sql\n);\n";
		$out = (new CallRewriter())->rewrite($source);

		self::assertSame(substr_count($source, "\n"), substr_count($out, "\n"));
		self::assertSame("<?php\n" . self::HELPER . "query(\$db\n,\n\t\$sql\n);\n", $out);
	}

	public function testRunningTwiceChangesNothingTheSecondTime(): void
	{
		$once = (new CallRewriter())->rewrite('<?php $a->query()->getEscaped($b->quoteName($c));');

		self::assertSame($once, (new CallRewriter())->rewrite($once));
	}

	public function testLeavesASourceWithNoCallAsItIs(): void
	{
		$source = "<?php\n// nothing here\n";

		self::assertSame($source, (new CallRewriter())->rewrite($source));
	}
}

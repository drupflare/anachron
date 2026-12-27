<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Php;

use Drupflare\Anachron\Php\DeprecationRewriter;
use Drupflare\Anachron\Php\SyntaxRewriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SyntaxRewriterTest extends TestCase
{
	/**
	 * Curly offsets with the expected square-bracket form.
	 *
	 * @return array<string, array{string, string}>
	 *   Source and expected output, keyed by case name.
	 */
	public static function positiveCases(): array
	{
		return [
			'variable offset' => ['<?php $str{0};', '<?php $str[0];'],
			'chained offsets' => ['<?php $a{0}{1};', '<?php $a[0][1];'],
			'offset after index' => ['<?php $a[1]{0};', '<?php $a[1][0];'],
			'property offset' => ['<?php $this->name{0};', '<?php $this->name[0];'],
			'nullsafe property offset' => ['<?php $a?->name{0};', '<?php $a?->name[0];'],
			'spaced offset' => ['<?php $str {0};', '<?php $str [0];'],
			'spaced chained offsets' => ['<?php $a {0} {1};', '<?php $a [0] [1];'],
			'offset on a new line' => ["<?php \$a\n{0};", "<?php \$a\n[0];"],
			'nested offset' => ['<?php $a{$b{0}};', '<?php $a[$b[0]];'],
			'offset with string interpolation' => ['<?php $a{"{$b}"};', '<?php $a["{$b}"];'],
			'offset with dollar brace interpolation' => ['<?php $a{"${b}"};', '<?php $a["${b}"];'],
		];
	}

	/**
	 * Source that must come back byte-identical.
	 *
	 * @return array<string, array{string}>
	 *   Source keyed by case name.
	 */
	public static function negativeCases(): array
	{
		return [
			'interpolation in double quotes' => ['<?php $x = "{$a[0]} ${b} $c{0}";'],
			'heredoc' => ["<?php\n\$x = <<<EOT\n{\$a['x']} \$b{0}\nEOT;\n"],
			'single quoted string' => ["<?php \$s = '\$a{0}';"],
			'line comment' => ["<?php // \$a{0}\n\$c = 1;"],
			'block comment' => ['<?php /* $b{1} */ $c = 1;'],
			'if block' => ['<?php if ($a) { $b = 1; }'],
			'else and try blocks' => ['<?php if ($a) { } else { } try { } catch (E $e) { }'],
			'class with methods' => [
				"<?php\nclass C {\n\tpublic function f(\$a) {\n\t\treturn \$a;\n\t}\n}\n",
			],
			'closure' => ['<?php $f = function ($x) use ($y) { return $x + $y; };'],
			'switch and match' => [
				"<?php switch (\$a) { case 1: break; }\n\$r = match (\$a) { 1 => 'x' };",
			],
			'declare block' => ['<?php declare(ticks=1) { $a = 1; }'],
			'trait use block' => ['<?php class C { use T { f as g; } }'],
			'class extends and implements' => ['<?php class C extends B implements I { }'],
			'property hook after whitespace' => ["<?php class C { public \$name { get => 'x'; } }"],
			'bare block after a block' => ['<?php if ($a) { } { $b = 2; }'],
			'empty offset' => ['<?php $a{};'],
			'property hook with get block' => [
				'<?php class C { public $name{ get { return 1; } } }',
			],
			'property hook with set parameter' => [
				'<?php class C { public $name{ set(string $v) { $this->n = $v; } } }',
			],
			'property hook with arrow' => ["<?php class C { public \$name{ get => 'x'; } }"],
		];
	}

	#[DataProvider('positiveCases')]
	public function testRewritesCurlyOffsetsToSquareBrackets(string $source, string $expected): void
	{
		$this->assertSame($expected, (new SyntaxRewriter())->rewrite($source));
	}

	#[DataProvider('positiveCases')]
	public function testSourceWithCurlyOffsetFailsPhpLint(string $source, string $expected): void
	{
		$this->assertNotSame(0, $this->lint($source));
	}

	#[DataProvider('positiveCases')]
	public function testRewrittenOutputPassesPhpLint(string $source, string $expected): void
	{
		$this->assertSame(0, $this->lint((new SyntaxRewriter())->rewrite($source)));
	}

	#[DataProvider('positiveCases')]
	public function testRewritingTwiceEqualsRewritingOnce(string $source, string $expected): void
	{
		$once = (new SyntaxRewriter())->rewrite($source);
		$this->assertSame($once, (new SyntaxRewriter())->rewrite($once));
	}

	#[DataProvider('negativeCases')]
	public function testOtherSyntaxIsReturnedByteIdentical(string $source): void
	{
		$this->assertSame($source, (new SyntaxRewriter())->rewrite($source));
	}

	public function testADrupalSevenTreeTranslatesThroughAHelperButKeepsMethodCalls(): void
	{
		$rewriter = new SyntaxRewriter(legacyCalls: SyntaxRewriter::D7_ARRAY_CALLS);

		$this->assertSame(
			"<?php\n\$a[legacy_t('System')] = \$this->t('x') . T::t('y');\n",
			$rewriter->rewrite("<?php\n\$a[t('System')] = \$this->t('x') . T::t('y');\n"),
		);
	}

	public function testNewlineCountIsPreserved(): void
	{
		$source = "<?php\n\$a{0};\n\n\$b{\$c{1}}{2};\n\$d = \"x\";\n";
		$rewritten = (new SyntaxRewriter())->rewrite($source);

		$this->assertSame("<?php\n\$a[0];\n\n\$b[\$c[1]][2];\n\$d = \"x\";\n", $rewritten);
		$this->assertSame(substr_count($source, "\n"), substr_count($rewritten, "\n"));
	}

	/**
	 * Uses of the request time constant with the output when the expression is `time_now()`.
	 *
	 * @return array<string, array{string, string}>
	 *   Source and expected output, keyed by case name.
	 */
	public static function requestTimeCases(): array
	{
		return [
			'bare constant' => ['<?php $t = REQUEST_TIME;', '<?php $t = time_now();'],
			'in arithmetic' => [
				'<?php $t = REQUEST_TIME - 60 * 5;',
				'<?php $t = time_now() - 60 * 5;',
			],
			'fully qualified' => ['<?php $t = \REQUEST_TIME;', '<?php $t = time_now();'],
			'in a call argument' => [
				'<?php f($a, REQUEST_TIME + 1);',
				'<?php f($a, time_now() + 1);',
			],
			'in a ternary' => [
				'<?php $t = $a ? REQUEST_TIME : 0;',
				'<?php $t = $a ? time_now() : 0;',
			],
			'in an array value' => [
				"<?php \$a = ['t' => REQUEST_TIME];",
				"<?php \$a = ['t' => time_now()];",
			],
			'in a method body' => [
				'<?php class C { function f() { return REQUEST_TIME; } }',
				'<?php class C { function f() { return time_now(); } }',
			],
			'in a closure body' => [
				'<?php $f = function ($x) { return REQUEST_TIME; };',
				'<?php $f = function ($x) { return time_now(); };',
			],
			'in an arrow function body' => [
				'<?php $f = fn($x) => REQUEST_TIME;',
				'<?php $f = fn($x) => time_now();',
			],
			'in a static variable' => [
				'<?php function f() { static $t = REQUEST_TIME; }',
				'<?php function f() { static $t = time_now(); }',
			],
			'on its own line' => [
				"<?php\n\$t =\n\tREQUEST_TIME;\n",
				"<?php\n\$t =\n\ttime_now();\n",
			],
			'in a define call' => [
				"<?php define('X', REQUEST_TIME);",
				"<?php define('X', time_now());",
			],
			'node new limit' => [
				'<?php $t = NODE_NEW_LIMIT;',
				'<?php $t = \anachron_node_new_limit();',
			],
			'node new limit fully qualified' => [
				'<?php $t = \NODE_NEW_LIMIT;',
				'<?php $t = \anachron_node_new_limit();',
			],
			'node new limit in a comparison' => [
				'<?php if ($c > NODE_NEW_LIMIT) {}',
				'<?php if ($c > \anachron_node_new_limit()) {}',
			],
		];
	}

	/**
	 * Source that holds the name and must come back byte-identical.
	 *
	 * @return array<string, array{string}>
	 *   Source keyed by case name.
	 */
	public static function requestTimeNegativeCases(): array
	{
		return [
			'single quoted string' => ["<?php \$s = 'REQUEST_TIME';"],
			'double quoted string' => ['<?php $s = "REQUEST_TIME is a constant";'],
			'defined check' => ["<?php if (defined('REQUEST_TIME')) { \$a = 1; }"],
			'define call' => ["<?php define('REQUEST_TIME', 0);"],
			'comment' => ["<?php // REQUEST_TIME\n/* REQUEST_TIME */ \$a = 1;"],
			'property' => ['<?php $a->REQUEST_TIME; $b?->REQUEST_TIME;'],
			'class constant' => ['<?php $a = Clock::REQUEST_TIME;'],
			'function call' => ['<?php $a = REQUEST_TIME();'],
			'constant declaration' => ['<?php class C { const REQUEST_TIME = 1; }'],
			'function declaration' => ['<?php function REQUEST_TIME() { return 1; }'],
			'node new limit call' => ['<?php $a = NODE_NEW_LIMIT();'],
			'node new limit class constant' => ['<?php $a = Node::NODE_NEW_LIMIT;'],
			'node new limit string' => ["<?php \$s = 'NODE_NEW_LIMIT';"],
			'longer name' => ['<?php $a = REQUEST_TIME_FLOAT + MY_REQUEST_TIME;'],
			'named argument' => ['<?php f(REQUEST_TIME: 1);'],
		];
	}

	/**
	 * Uses PHP evaluates at compile time, each with the position it names.
	 *
	 * @return array<string, array{string, string}>
	 *   Source and the reason given, keyed by case name.
	 */
	public static function requestTimeRefusedCases(): array
	{
		return [
			'method parameter default' => [
				'<?php class C { public function f(int $a, $t = REQUEST_TIME + 1) {} }',
				'a parameter default',
			],
			'arrow function parameter default' => [
				'<?php $f = fn($t = REQUEST_TIME) => $t;',
				'a parameter default',
			],
			'declaration without a body' => [
				'<?php interface I { public function f($t = REQUEST_TIME); }',
				'a parameter default',
			],
			'nested in a parameter default' => [
				'<?php function f($t = [REQUEST_TIME]) {}',
				'a parameter default',
			],
			'global constant' => ['<?php const STARTED = REQUEST_TIME;', 'a constant declaration'],
			'node new limit in a constant' => [
				'<?php const STARTED = NODE_NEW_LIMIT;',
				'a constant declaration',
			],
			'class constant' => [
				'<?php class C { const STARTED = REQUEST_TIME; }',
				'a constant declaration',
			],
			'property default' => [
				'<?php class C { public $t = REQUEST_TIME; }',
				'a class body outside a method',
			],
			'static property default' => [
				'<?php class C { public static $t = REQUEST_TIME; }',
				'a class body outside a method',
			],
		];
	}

	#[DataProvider('requestTimeCases')]
	public function testRequestTimeBecomesTheExpression(string $source, string $expected): void
	{
		$refused = [];
		$this->assertSame(
			$expected,
			(new SyntaxRewriter('time_now()'))->rewrite($source, $refused),
		);
		$this->assertSame([], $refused);
	}

	#[DataProvider('requestTimeCases')]
	public function testRequestTimeIsLeftAloneWithoutAnExpression(string $source): void
	{
		$this->assertSame($source, (new SyntaxRewriter())->rewrite($source));
	}

	#[DataProvider('requestTimeNegativeCases')]
	public function testRequestTimeLookalikesAreReturnedByteIdentical(string $source): void
	{
		$refused = [];
		$this->assertSame($source, (new SyntaxRewriter('time_now()'))->rewrite($source, $refused));
		$this->assertSame([], $refused);
	}

	#[DataProvider('requestTimeRefusedCases')]
	public function testRequestTimeInAConstantExpressionIsRefusedByLine(
		string $source,
		string $reason,
	): void {
		$refused = [];
		$this->assertSame($source, (new SyntaxRewriter('time_now()'))->rewrite($source, $refused));
		$this->assertSame([['line' => 1, 'reason' => $reason]], $refused);
	}

	public function testARefusedUseDoesNotStopTheOthersInTheFile(): void
	{
		$source = "<?php\nfunction f(\$t = REQUEST_TIME + 1) {\n\treturn REQUEST_TIME;\n}\n";
		$refused = [];
		$out = (new SyntaxRewriter('time_now()'))->rewrite($source, $refused);

		$this->assertSame(
			"<?php\nfunction f(\$t = REQUEST_TIME + 1) {\n\treturn time_now();\n}\n",
			$out,
		);
		$this->assertSame([['line' => 2, 'reason' => 'a parameter default']], $refused);
	}

	public function testUntypedParameterDefaultBecomesNullAndAssignsInTheBody(): void
	{
		$refused = [];
		$out = (new SyntaxRewriter('time_now()'))->rewrite(
			'<?php function f($t = REQUEST_TIME) { return $t; }',
			$refused,
		);

		$this->assertSame(
			'<?php function f($t = null) { if ($t === null) { $t = time_now(); } return $t; }',
			$out,
		);
		$this->assertSame([], $refused);
	}

	public function testNodeNewLimitDefaultBecomesNullAndAssignsInTheBody(): void
	{
		$refused = [];
		$out = (new SyntaxRewriter('time_now()'))->rewrite(
			'<?php function f($t = NODE_NEW_LIMIT) { return $t; }',
			$refused,
		);

		$this->assertSame(
			'<?php function f($t = null) { if ($t === null) { $t = \anachron_node_new_limit(); } return $t; }',
			$out,
		);
		$this->assertSame([], $refused);
	}

	public function testReferenceAndClosureParameterDefaultsAreRewritten(): void
	{
		$refused = [];
		$out = (new SyntaxRewriter('time_now()'))->rewrite(
			'<?php $f = function (&$t = REQUEST_TIME) { return $t; };',
			$refused,
		);

		$this->assertSame(
			'<?php $f = function (&$t = null) { if ($t === null) { $t = time_now(); } return $t; };',
			$out,
		);
		$this->assertSame([], $refused);
	}

	public function testRewrittenParameterDefaultPassesLintAndKeepsTheLineCount(): void
	{
		$source = "<?php\nfunction f(\$t = REQUEST_TIME) {\n\treturn \$t;\n}\n";
		$out = (new SyntaxRewriter('\Drupal::time()->getRequestTime()'))->rewrite($source);

		$this->assertSame(0, $this->lint($out));
		$this->assertSame(substr_count($source, "\n"), substr_count($out, "\n"));
	}

	public function testCreateFunctionWithLiteralArgumentsBecomesAStaticClosure(): void
	{
		$refused = [];
		$out = (new SyntaxRewriter())->rewrite(
			"<?php \$f = create_function('\$a', 'return \$a * 2;'); echo \$f(3);",
			$refused,
		);

		$this->assertSame(
			"<?php \$f = static function (\$a) {return \$a * 2;}; echo \$f(3);",
			$out,
		);
		$this->assertSame([], $refused);
		$this->assertSame(0, $this->lint($out));
	}

	public function testCreateFunctionDecodesSingleQuoteEscapesAndAcceptsDoubleQuotes(): void
	{
		$refused = [];
		$out = (new SyntaxRewriter())->rewrite(
			"<?php \$f = create_function('', 'return \\'x\\';'); \$g = create_function(\"\", \"return 1;\");",
			$refused,
		);

		$this->assertSame(
			"<?php \$f = static function () {return 'x';}; \$g = static function () {return 1;};",
			$out,
		);
		$this->assertSame([], $refused);
	}

	public function testCreateFunctionWithANonLiteralArgumentIsRefusedByLine(): void
	{
		$source = "<?php\n\$f = create_function(\$args, 'return 1;');\n";
		$refused = [];
		$out = (new SyntaxRewriter())->rewrite($source, $refused);

		// the helper reads the body at run time; the line is still listed
		$this->assertSame(str_replace('create_function', 'legacy_create_function', $source), $out);
		$this->assertSame(
			[
				[
					'line' => 2,
					'reason' =>
						'a create_function call with an argument that is not a string literal',
				],
			],
			$refused,
		);
	}

	public function testCreateFunctionKeepsTheLineCountWhenItSpansLines(): void
	{
		$source = "<?php\n\$f = create_function('\$a',\n\t'return \$a;');\n";
		$out = (new SyntaxRewriter())->rewrite($source);

		$this->assertSame(substr_count($source, "\n"), substr_count($out, "\n"));
		$this->assertSame(0, $this->lint($out));
	}

	/**
	 * Double quoted create_function bodies that interpolate, with the closure they become.
	 */
	public static function createFunctionInterpolations(): array
	{
		return [
			'simple variable, as the chain menu access module wrote it' => [
				'<?php $f = create_function(\'$p\', "return preg_match(\'#^$path/[^/]*$#\', \\$p);");',
				'<?php $f = static function ($p) use ($path) {' .
				'return preg_match(\'#^\' . $path . \'/[^/]*$#\', $p);};',
			],
			'braces form' => [
				'<?php $f = create_function(\'$p\', "return preg_match(\'#^{$path}/#\', \\$p);");',
				'<?php $f = static function ($p) use ($path) {' .
				'return preg_match(\'#^\' . $path . \'/#\', $p);};',
			],
			'two interpolations, one repeated' => [
				'<?php $f = create_function(\'$p\', "return \'$a\' . \'$b\' . \'$a\' . \\$p;");',
				'<?php $f = static function ($p) use ($a, $b) {' .
				'return \'\' . $a . \'\' . \'\' . $b . \'\' . \'\' . $a . \'\' . $p;};',
			],
			'regex escape kept as PHP keeps it' => [
				'<?php $f = create_function(\'$p\', "return preg_match(\'#\\d+#\', \\$p);");',
				'<?php $f = static function ($p) {return preg_match(\'#\d+#\', $p);};',
			],
			'escaped double quote in a literal' => [
				'<?php $f = create_function(\'\', "return \'say \\"hi\\"\';");',
				'<?php $f = static function () {return \'say "hi"\';};',
			],
			'variable not interpolated is not captured' => [
				'<?php $f = create_function(\'\', "return \'$a\' . \\$b;");',
				'<?php $f = static function () use ($a) {return \'\' . $a . \'\' . $b;};',
			],
		];
	}

	/**
	 * Calls whose interpolation would be spliced into code, or cannot be captured.
	 */
	public static function createFunctionRefusals(): array
	{
		return [
			'interpolation outside a literal' => [
				'<?php $f = create_function(\'$p\', "return \\$p + $n;");',
				'a create_function call that interpolates a value outside a single-quoted ' .
				'literal of its code',
			],
			'backslash before an interpolation' => [
				'<?php $f = create_function(\'\', "return \'\\\\$x\';");',
				'a create_function call that interpolates a value outside a single-quoted ' .
				'literal of its code',
			],
			'method call' => [
				'<?php $f = create_function(\'$p\', "return \'{$obj->name()}\' . \\$p;");',
				'a create_function call whose string interpolates more than a plain variable',
			],
			'array element' => [
				'<?php $f = create_function(\'$p\', "return \'$a[k]\' . \\$p;");',
				'a create_function call whose string interpolates more than a plain variable',
			],
			'this' => [
				'<?php $f = create_function(\'\', "return \'$this\';");',
				'a create_function call that interpolates $this, a superglobal or a parameter',
			],
			'parameter name' => [
				'<?php $f = create_function(\'$p\', "return \'$p\';");',
				'a create_function call that interpolates $this, a superglobal or a parameter',
			],
			'operator that binds tighter' => [
				'<?php $f = create_function(\'$p\', "return -\'{$q}\' . \\$p;");',
				'a create_function call that interpolates a value beside an operator that ' .
				'binds tighter than concatenation',
			],
			'newline escape in a double quoted body' => [
				'<?php $f = create_function(\'\', "return 1;\\n");',
				'a create_function call with an argument that is not a string literal',
			],
		];
	}

	#[DataProvider('createFunctionInterpolations')]
	public function testCreateFunctionInterpolationsBecomeClosuresThatPassLint(
		string $source,
		string $closure,
	): void {
		$refused = [];
		$out = (new SyntaxRewriter())->rewrite($source, $refused);

		$this->assertSame($closure, $out);
		$this->assertSame([], $refused);
		$this->assertSame(0, $this->lint($out));
	}

	#[DataProvider('createFunctionRefusals')]
	public function testCreateFunctionThatCannotBeSafelyInterpolatedIsRefusedByLine(
		string $source,
		string $reason,
	): void {
		$refused = [];
		$out = (new SyntaxRewriter())->rewrite($source, $refused);

		$this->assertSame(str_replace('create_function', 'legacy_create_function', $source), $out);
		$this->assertSame([['line' => 1, 'reason' => $reason]], $refused);
	}

	public function testRequestTimeRewritesPassPhpLintAndKeepTheLineCount(): void
	{
		$source =
			"<?php\nclass C {\n\tpublic function f(\$a) {\n\t\treturn REQUEST_TIME - \$a;\n\t}\n}\n";
		$out = (new SyntaxRewriter('\Drupal::time()->getRequestTime()'))->rewrite($source);

		$this->assertSame(0, $this->lint($out));
		$this->assertSame(substr_count($source, "\n"), substr_count($out, "\n"));
		$this->assertStringContainsString('\Drupal::time()->getRequestTime() - $a', $out);
	}

	public function testCurlyOffsetsAndRequestTimeRewriteTogether(): void
	{
		$out = (new SyntaxRewriter('time_now()'))->rewrite('<?php $a{0} . REQUEST_TIME . $b{1};');
		$this->assertSame('<?php $a[0] . time_now() . $b[1];', $out);
	}

	/**
	 * Parameters named `state` whose array type goes, with the expected output.
	 *
	 * @return array<string, array{string, string}>
	 *   Source and expected output, keyed by case name.
	 */
	public static function untypedCases(): array
	{
		return [
			'array' => [
				'<?php function f($form, array $state) {}',
				'<?php function f($form,  $state) {}',
			],
			'by reference' => [
				'<?php function f(array &$state) {}',
				'<?php function f( &$state) {}',
			],
			'nullable' => ['<?php function f(?array $state) {}', '<?php function f( $state) {}'],
			'union with null' => [
				'<?php function f(array|null $state) {}',
				'<?php function f( $state) {}',
			],
			'with a default' => [
				'<?php function f(array $state = []) {}',
				'<?php function f( $state = []) {}',
			],
			'method' => [
				'<?php class C { public function f(array &$state, $x) {} }',
				'<?php class C { public function f( $state, $x) {} }',
			],
			'method by reference without a type' => [
				'<?php class C { public function f(&$state) {} }',
				'<?php class C { public function f($state) {} }',
			],
			'method in an interface' => [
				'<?php interface I { public function f(&$state); }',
				'<?php interface I { public function f($state); }',
			],
			'closure' => [
				'<?php $f = function (array $state) {};',
				'<?php $f = function ( $state) {};',
			],
			'arrow function' => [
				'<?php $f = fn(array $state) => 1;',
				'<?php $f = fn( $state) => 1;',
			],
			'type on its own line' => [
				"<?php function f(\n\tarray\n\t\$state\n) {}",
				"<?php function f(\n\t\n\t\$state\n) {}",
			],
		];
	}

	/**
	 * Source with a parameter named `state` that must come back byte-identical.
	 *
	 * @return array<string, array{string}>
	 *   Source keyed by case name.
	 */
	public static function untypedNegativeCases(): array
	{
		return [
			'no type' => ['<?php function f($state) {}'],
			'other name' => ['<?php function f(array $other) {}'],
			'other type' => ['<?php function f(FormState $state) {}'],
			'string type' => ['<?php function f(string $state) {}'],
			'variable in a body' => ['<?php function f($a) { $x = array($state); return $state; }'],
			'variable in a call' => ['<?php g(array(), $state);'],
			'promoted property' => [
				'<?php class C { public function __construct(public array $state) {} }',
			],
			'free function by reference without a type' => ['<?php function f(&$state) {}'],
			'closure by reference' => ['<?php $f = function (&$state) {};'],
			'closure inside a method by reference' => [
				'<?php class C { public function f() { $g = function (&$state) {}; } }',
			],
			'class name check before a conditional function' => [
				"<?php if (Foo::class) {\n\tfunction f(&\$state) {}\n}\n",
			],
			'promoted property by reference' => [
				'<?php class C { public function __construct(public array &$state) {} }',
			],
			'method by reference with another name' => [
				'<?php class C { public function f(&$other) {} }',
			],
		];
	}

	#[DataProvider('untypedCases')]
	public function testTheArrayTypeOfANamedParameterIsDropped(
		string $source,
		string $expected,
	): void {
		$this->assertSame($expected, (new SyntaxRewriter(null, ['state']))->rewrite($source));
	}

	#[DataProvider('untypedCases')]
	public function testDroppingATypeKeepsTheLineCountAndPassesPhpLint(string $source): void
	{
		$out = (new SyntaxRewriter(null, ['state']))->rewrite($source);
		$this->assertSame(0, $this->lint($out));
		$this->assertSame(substr_count($source, "\n"), substr_count($out, "\n"));
	}

	#[DataProvider('untypedCases')]
	public function testNoParameterIsUntypedWithoutAName(string $source): void
	{
		$this->assertSame($source, (new SyntaxRewriter())->rewrite($source));
	}

	#[DataProvider('untypedNegativeCases')]
	public function testOtherParametersKeepTheirTypes(string $source): void
	{
		$this->assertSame($source, (new SyntaxRewriter(null, ['state']))->rewrite($source));
	}

	public function testCurlyOffsetAndImplicitNullableAreBothRewritten(): void
	{
		$source = "<?php\nfunction f(Foo \$a = null) {\n\treturn \$a{0};\n}\n";
		$out = (new SyntaxRewriter(null, [], new DeprecationRewriter()))->rewrite($source);

		$this->assertSame("<?php\nfunction f(?Foo \$a = null) {\n\treturn \$a[0];\n}\n", $out);
		$this->assertSame(0, $this->lint($out));
	}

	public function testDeprecationRowsJoinTheRefusedRows(): void
	{
		$refused = [];
		$source =
			"<?php\n\$t = REQUEST_TIME;\nreadonly class R {}\nclass C { public \$t = REQUEST_TIME; }\n";
		(new SyntaxRewriter('now()', [], new DeprecationRewriter()))->rewrite($source, $refused);

		$this->assertSame(
			[
				['line' => 4, 'reason' => 'a class body outside a method'],
				[
					'line' => 3,
					'reason' => 'a readonly class cannot take the AllowDynamicProperties attribute',
				],
			],
			$refused,
		);
	}

	public function testDeprecationsStayAsWrittenWithoutARewriter(): void
	{
		$source = '<?php function f(Foo $a = null) { return (boolean) $a; }';
		$this->assertSame($source, (new SyntaxRewriter())->rewrite($source));
	}

	/**
	 * Calls PHP 8 turns into fatal errors, with the output of the rewrite.
	 *
	 * @return array<string, array{string, string}>
	 *   Source and expected output, keyed by case name.
	 */
	public static function legacyCallCases(): array
	{
		return [
			'count' => ['<?php count($a);', '<?php legacy_count($a);'],
			'count with mode' => [
				'<?php count($a, COUNT_RECURSIVE);',
				'<?php legacy_count($a, COUNT_RECURSIVE);',
			],
			'implode' => [
				"<?php \$s = implode(',', \$a);",
				"<?php \$s = legacy_implode(',', \$a);",
			],
			'in_array' => ['<?php in_array($x, $h);', '<?php legacy_in_array($x, $h);'],
			'array_keys' => ['<?php array_keys($a);', '<?php legacy_array_keys($a);'],
			'array_values' => ['<?php array_values($a);', '<?php legacy_array_values($a);'],
			'array_merge' => ['<?php array_merge($a, $b);', '<?php legacy_array_merge($a, $b);'],
			'array_key_exists' => [
				'<?php array_key_exists($k, $o);',
				'<?php legacy_array_key_exists($k, $o);',
			],
			'fgetcsv' => ['<?php fgetcsv($h);', '<?php legacy_fgetcsv($h);'],
			'fgets' => ['<?php fgets($h);', '<?php legacy_fgets($h);'],
			'fread' => ['<?php fread($h, 8);', '<?php legacy_fread($h, 8);'],
			'fwrite' => ['<?php fwrite($h, $s);', '<?php legacy_fwrite($h, $s);'],
			'fclose' => ['<?php fclose($h);', '<?php legacy_fclose($h);'],
			'fully qualified' => ['<?php \count($a);', '<?php \legacy_count($a);'],
			'call_user_func_array' => [
				'<?php call_user_func_array($cb, $args);',
				'<?php call_user_func_array($cb, legacy_positional($args));',
			],
			'call_user_func_array with a literal' => [
				'<?php call_user_func_array([$this, "f"], [1, 2]);',
				'<?php call_user_func_array([$this, "f"], legacy_positional([1, 2]));',
			],
		];
	}

	/**
	 * Names and text that look like the calls but are not calls to the function.
	 *
	 * @return array<string, array{string}>
	 *   Source that must come back byte-identical.
	 */
	public static function legacyCallLookalikes(): array
	{
		return [
			'method' => ['<?php $o->count($a);'],
			'nullsafe method' => ['<?php $o?->fgetcsv($h);'],
			'static method' => ['<?php Foo::implode(",", $a);'],
			'declaration' => ['<?php class C { public function count($a) {} }'],
			'string' => ["<?php \$s = 'count(\$a)';"],
			'comment' => ['<?php // fclose($h);'],
			'constant name without a call' => ['<?php $x = count;'],
			'function name in a string call' => ['<?php $f = "count";'],
			'file that declares its own count' => [
				'<?php namespace A; function count($x) { return 1; } count($y);',
			],
		];
	}

	#[DataProvider('legacyCallCases')]
	public function testPhp8FatalCallsAreRenamedToHelpers(string $source, string $expected): void
	{
		$this->assertSame($expected, (new SyntaxRewriter())->rewrite($source));
	}

	#[DataProvider('legacyCallCases')]
	public function testRenamedCallsPassPhpLint(string $source, string $expected): void
	{
		$this->assertSame(0, $this->lint((new SyntaxRewriter())->rewrite($source)));
	}

	#[DataProvider('legacyCallLookalikes')]
	public function testOtherCallsAndTextAreReturnedByteIdentical(string $source): void
	{
		$this->assertSame($source, (new SyntaxRewriter())->rewrite($source));
	}

	public function testRenamedCallsKeepTheLineCount(): void
	{
		$source = "<?php\n\$n = count(\n\t\$a\n);\n\$s = fgetcsv(\$h);\n";
		$rewritten = (new SyntaxRewriter())->rewrite($source);

		$this->assertSame(
			"<?php\n\$n = legacy_count(\n\t\$a\n);\n\$s = legacy_fgetcsv(\$h);\n",
			$rewritten,
		);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function nullArrayCallCases(): array
	{
		return [
			'by value' => ['<?php array_filter($a);', '<?php legacy_array_filter($a);'],
			'by reference' => ['<?php sort($a);', '<?php legacy_sort($a);'],
			'by reference with a flag' => [
				'<?php ksort($a, SORT_STRING);',
				'<?php legacy_ksort($a, SORT_STRING);',
			],
			'fully qualified' => ['<?php \array_pop($a);', '<?php \legacy_array_pop($a);'],
			'sizeof' => ['<?php sizeof($a);', '<?php legacy_sizeof($a);'],
			'a method is left alone' => ['<?php $this->sort($a);', '<?php $this->sort($a);'],
		];
	}

	#[DataProvider('nullArrayCallCases')]
	public function testNullArrayCallsGoToTheirHelpersOnlyForD7Trees(
		string $source,
		string $expected,
	): void {
		$rewriter = new SyntaxRewriter(legacyCalls: SyntaxRewriter::D7_ARRAY_CALLS);
		$this->assertSame($expected, $rewriter->rewrite($source));
		$this->assertSame($source, (new SyntaxRewriter())->rewrite($source));
	}

	public function testNullArrayCallsKeepTheirLineCountAndPassLint(): void
	{
		$source = "<?php\n\$n = array_filter(\n\t\$a\n);\nsort(\$b);\n";
		$rewritten = (new SyntaxRewriter(legacyCalls: SyntaxRewriter::D7_ARRAY_CALLS))->rewrite(
			$source,
		);

		$this->assertSame(
			"<?php\n\$n = legacy_array_filter(\n\t\$a\n);\nlegacy_sort(\$b);\n",
			$rewritten,
		);
		$this->assertSame(0, $this->lint($rewritten));
	}

	public function testAFileThatDeclaresANullArrayNameKeepsItsCalls(): void
	{
		$source = "<?php\nsort(\$a);\nfunction sort(\$a) {}\n";
		$this->assertSame(
			$source,
			(new SyntaxRewriter(legacyCalls: SyntaxRewriter::D7_ARRAY_CALLS))->rewrite($source),
		);
	}

	public function testAnExtraLegacyCallIsRenamedOnlyWhenAskedAndNotInAFileThatDeclaresIt(): void
	{
		$call = "<?php\nentity_delete_multiple('node', \$ids);\n";
		$rewriter = new SyntaxRewriter(legacyCalls: ['entity_delete_multiple']);

		$this->assertSame(
			"<?php\nlegacy_entity_delete_multiple('node', \$ids);\n",
			$rewriter->rewrite($call),
		);
		$this->assertSame($call, (new SyntaxRewriter())->rewrite($call));
		$declaring = $call . "function entity_delete_multiple(\$type, \$ids) {}\n";
		$this->assertSame($declaring, $rewriter->rewrite($declaring));
	}

	/**
	 * Reference assignments into `$form_state`, which Drupal 11 passes as an object.
	 *
	 * @return array<string, array{string, string}>
	 *   The source and what the rewrite must give.
	 */
	public static function formStateReferenceCases(): array
	{
		return [
			'one dimension' => [
				"<?php \$form_state['view'] = &\$view;",
				"<?php \$form_state['view'] = \$view;",
			],
			'nested dimensions' => [
				"<?php \$form_state['a']['b'] = &\$view;",
				"<?php \$form_state['a']['b'] = \$view;",
			],
			'space after the marker' => [
				"<?php \$form_state['view'] = & \$view;",
				"<?php \$form_state['view'] = \$view;",
			],
		];
	}

	/**
	 * Reference assignments that PHP 8 accepts, so they stay as written.
	 *
	 * @return array<string, array{string}>
	 *   Source that must come back byte-identical.
	 */
	public static function formStateReferenceLookalikes(): array
	{
		return [
			'other array' => ["<?php \$values['view'] = &\$view;"],
			'whole variable' => ['<?php $form_state = &$view;'],
			'value copy' => ["<?php \$form_state['view'] = \$view;"],
		];
	}

	/**
	 * Calls to `t()` used as array keys, which Drupal 11 returns as objects.
	 *
	 * @return array<string, array{string, string}>
	 *   The source and what the rewrite must give.
	 */
	public static function translatedKeyCases(): array
	{
		return [
			'dimension' => [
				"<?php \$options[t('Fields')] = 1;",
				"<?php \$options[(string) t('Fields')] = 1;",
			],
			'nested dimensions' => [
				"<?php \$a[t('x')][t('y')] = 1;",
				"<?php \$a[(string) t('x')][(string) t('y')] = 1;",
			],
			'array key' => [
				"<?php \$a = [t('Fields') => 1];",
				"<?php \$a = [(string) t('Fields') => 1];",
			],
			'array() key' => [
				"<?php \$a = array(t('Fields') => 1);",
				"<?php \$a = array((string) t('Fields') => 1);",
			],
		];
	}

	/**
	 * Calls to `t()` that are values or parts of a larger key, which stay as written.
	 *
	 * @return array<string, array{string}>
	 *   Source that must come back byte-identical.
	 */
	public static function translatedKeyLookalikes(): array
	{
		return [
			'list value' => ["<?php \$a = [t('Fields')];"],
			'scalar value' => ["<?php \$a = t('Fields');"],
			'value in an array' => ["<?php \$a = ['k' => t('Fields')];"],
			'part of a concatenated key' => ["<?php \$a[t('x') . 'y'] = 1;"],
			'method named t' => ['<?php $a[$o->t("x")] = 1;'],
			'another function' => ["<?php \$a[u('x')] = 1;"],
		];
	}

	#[DataProvider('formStateReferenceCases')]
	public function testFormStateReferenceLosesItsMarker(string $source, string $expected): void
	{
		$this->assertSame($expected, (new SyntaxRewriter())->rewrite($source));
	}

	#[DataProvider('formStateReferenceCases')]
	public function testFormStateReferenceRewritesPassPhpLint(
		string $source,
		string $expected,
	): void {
		$this->assertSame(0, $this->lint((new SyntaxRewriter())->rewrite($source)));
	}

	#[DataProvider('formStateReferenceLookalikes')]
	public function testOtherReferencesAreReturnedByteIdentical(string $source): void
	{
		$this->assertSame($source, (new SyntaxRewriter())->rewrite($source));
	}

	#[DataProvider('translatedKeyCases')]
	public function testTranslatedKeyBecomesAString(string $source, string $expected): void
	{
		$this->assertSame($expected, (new SyntaxRewriter())->rewrite($source));
	}

	#[DataProvider('translatedKeyCases')]
	public function testTranslatedKeyRewritesPassPhpLint(string $source, string $expected): void
	{
		$this->assertSame(0, $this->lint((new SyntaxRewriter())->rewrite($source)));
	}

	#[DataProvider('translatedKeyLookalikes')]
	public function testTranslatedCallsOutsideAKeyAreReturnedByteIdentical(string $source): void
	{
		$this->assertSame($source, (new SyntaxRewriter())->rewrite($source));
	}

	private function lint(string $code): int
	{
		$path = tempnam(sys_get_temp_dir(), 'anachron-syntax');
		file_put_contents($path, $code);
		$command = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1';
		exec($command, $output, $status);
		unlink($path);
		return $status;
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Php;

use Drupflare\Anachron\Php\DeprecationRewriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeprecationRewriterTest extends TestCase
{
	/**
	 * Implicit nullable parameter types.
	 *
	 * @return array<string, array{string, string, bool}>
	 *   Source, expected output and whether the dynamic property attribute is on, by case name.
	 */
	public static function nullableCases(): array
	{
		return [
			'class type' => [
				'<?php function f(Foo $x = null) {}',
				'<?php function f(?Foo $x = null) {}',
				false,
			],
			'upper case null' => [
				'<?php function f(Foo $x = NULL) {}',
				'<?php function f(?Foo $x = NULL) {}',
				false,
			],
			'qualified name' => [
				'<?php function f(\A\B $x = null, A\B $y = null) {}',
				'<?php function f(?\A\B $x = null, ?A\B $y = null) {}',
				false,
			],
			'array type' => [
				'<?php function f(array $x = null) {}',
				'<?php function f(?array $x = null) {}',
				false,
			],
			'callable type' => [
				'<?php function f(callable $x = null) {}',
				'<?php function f(?callable $x = null) {}',
				false,
			],
			'union type' => [
				'<?php function f(A|B $x = null) {}',
				'<?php function f(A|B|null $x = null) {}',
				false,
			],
			'union with a builtin' => [
				'<?php function f(array|string $x = null) {}',
				'<?php function f(array|string|null $x = null) {}',
				false,
			],
			'by reference' => [
				'<?php function f(Foo &$x = null) {}',
				'<?php function f(?Foo &$x = null) {}',
				false,
			],
			'returning a reference' => [
				'<?php function &f(Foo $x = null) {}',
				'<?php function &f(?Foo $x = null) {}',
				false,
			],
			'method' => [
				'<?php class C1 { public function f(Foo $x = null) {} }',
				'<?php class C1 { public function f(?Foo $x = null) {} }',
				false,
			],
			'abstract method' => [
				'<?php abstract class C2 { abstract public function f(Foo $x = null); }',
				'<?php abstract class C2 { abstract public function f(?Foo $x = null); }',
				false,
			],
			'closure' => [
				'<?php $f = function (Foo $x = null) use ($y) {};',
				'<?php $f = function (?Foo $x = null) use ($y) {};',
				false,
			],
			'static closure' => [
				'<?php $f = static function (Foo $x = null) {};',
				'<?php $f = static function (?Foo $x = null) {};',
				false,
			],
			'arrow function' => [
				'<?php $f = fn(Foo $x = null) => $x;',
				'<?php $f = fn(?Foo $x = null) => $x;',
				false,
			],
			'constructor promotion' => [
				'<?php class C3 { public function __construct(public Foo $x = null) {} }',
				'<?php class C3 { public function __construct(public ?Foo $x = null) {} }',
				false,
			],
			'promotion with readonly' => [
				'<?php class C4 { public function __construct(private readonly Foo $x = null) {} }',
				'<?php class C4 { public function __construct(private readonly ?Foo $x = null) {} }',
				false,
			],
			'nested closure parameter list' => [
				'<?php function f(Foo $a = null) { return function (Bar $b = null) { return fn(Baz $c = null) => 1; }; }',
				'<?php function f(?Foo $a = null) { return function (?Bar $b = null) { return fn(?Baz $c = null) => 1; }; }',
				false,
			],
			'closure in an argument' => [
				'<?php array_map(function (Foo $x = null) {}, $a);',
				'<?php array_map(function (?Foo $x = null) {}, $a);',
				false,
			],
			'attribute on the parameter' => [
				'<?php function f(#[Attr([1, 2])] Foo $x = null) {}',
				'<?php function f(#[Attr([1, 2])] ?Foo $x = null) {}',
				false,
			],
			'parameter on its own lines' => [
				"<?php function f(\n\tFoo\n\t\$x\n\t\t= null,\n\tint \$y = 1\n) {}",
				"<?php function f(\n\t?Foo\n\t\$x\n\t\t= null,\n\tint \$y = 1\n) {}",
				false,
			],
			'comment between the type and the variable' => [
				'<?php function f(Foo /* c */ $x = null) {}',
				'<?php function f(?Foo /* c */ $x = null) {}',
				false,
			],
		];
	}

	/**
	 * Optional parameters before a required one.
	 *
	 * @return array<string, array{string, string, bool}>
	 *   Source, expected output and whether the dynamic property attribute is on, by case name.
	 */
	public static function optionalCases(): array
	{
		return [
			'untyped default' => [
				'<?php function f($a = 1, $b) {}',
				'<?php function f($a, $b) {}',
				false,
			],
			'typed default' => [
				'<?php function f(int $a = 5, $b) {}',
				'<?php function f(int $a, $b) {}',
				false,
			],
			'untyped null default' => [
				'<?php function f($a = null, $b) {}',
				'<?php function f($a, $b) {}',
				false,
			],
			'typed null default becomes required nullable' => [
				'<?php function f(Foo $a = null, $b) {}',
				'<?php function f(?Foo $a, $b) {}',
				false,
			],
			'already nullable' => [
				'<?php function f(?Foo $a = null, $b) {}',
				'<?php function f(?Foo $a, $b) {}',
				false,
			],
			'union with null' => [
				'<?php function f(A|null $a = null, $b) {}',
				'<?php function f(A|null $a, $b) {}',
				false,
			],
			'union without null' => [
				'<?php function f(A|B $a = null, $b) {}',
				'<?php function f(A|B|null $a, $b) {}',
				false,
			],
			'mixed' => [
				'<?php function f(mixed $a = null, $b) {}',
				'<?php function f(mixed $a, $b) {}',
				false,
			],
			'several optional parameters' => [
				'<?php function f($a = 1, $b = 2, $c) {}',
				'<?php function f($a, $b, $c) {}',
				false,
			],
			'optional between required' => [
				'<?php function f($a, $b = 2, $c) {}',
				'<?php function f($a, $b, $c) {}',
				false,
			],
			'optional after the required one' => [
				'<?php function f($a, $b = 2, $c = 3) {}',
				'<?php function f($a, $b = 2, $c = 3) {}',
				false,
			],
			'variadic is not required' => [
				'<?php function f($a = 1, ...$rest) {}',
				'<?php function f($a = 1, ...$rest) {}',
				false,
			],
			'variadic after a required parameter' => [
				'<?php function f($a = 1, $b, ...$rest) {}',
				'<?php function f($a, $b, ...$rest) {}',
				false,
			],
			'array default with commas' => [
				'<?php function f($a = array(1, 2), $b) {}',
				'<?php function f($a, $b) {}',
				false,
			],
			'short array default with a string' => [
				"<?php function f(\$a = ['x', 'y,z'], \$b) {}",
				'<?php function f($a, $b) {}',
				false,
			],
			'multi-line default keeps its lines' => [
				"<?php function f(\$a = array(\n\t1,\n\t2\n), \$b) {}",
				"<?php function f(\$a\n\n\n, \$b) {}",
				false,
			],
			'constant default' => [
				'<?php function f($a = PHP_INT_MAX, $b = Foo::X, $c) {}',
				'<?php function f($a, $b, $c) {}',
				false,
			],
			'by reference' => [
				'<?php function f(&$a = null, $b) {}',
				'<?php function f(&$a, $b) {}',
				false,
			],
			'method' => [
				'<?php class C5 { public function f($a = 1, $b) {} }',
				'<?php class C5 { public function f($a, $b) {} }',
				false,
			],
			'closure' => [
				'<?php $f = function ($a = 1, $b) use ($c) {};',
				'<?php $f = function ($a, $b) use ($c) {};',
				false,
			],
			'arrow function' => [
				'<?php $f = fn($a = 1, $b) => $a;',
				'<?php $f = fn($a, $b) => $a;',
				false,
			],
			'promotion' => [
				'<?php class C6 { public function __construct(public int $a = 1, $b) {} }',
				'<?php class C6 { public function __construct(public int $a, $b) {} }',
				false,
			],
			'comment after the default' => [
				'<?php function f($a = 1 /* c */, $b) {}',
				'<?php function f($a /* c */, $b) {}',
				false,
			],
		];
	}

	/**
	 * Dollar brace forms in strings.
	 *
	 * @return array<string, array{string, string, bool}>
	 *   Source, expected output and whether the dynamic property attribute is on, by case name.
	 */
	public static function interpolationCases(): array
	{
		return [
			'name' => ['<?php $s = "a ${b} c";', '<?php $s = "a {$b} c";', false],
			'name with an index' => [
				'<?php $s = "${b[1]} ${c[$i]}";',
				'<?php $s = "{$b[1]} {$c[$i]}";',
				false,
			],
			'name with a quoted key' => [
				'<?php $s = "${b[\'k\']}";',
				'<?php $s = "{$b[\'k\']}";',
				false,
			],
			'several in one string' => ['<?php $s = "${a}${b}";', '<?php $s = "{$a}{$b}";', false],
			'heredoc' => [
				"<?php\n\$s = <<<EOT\nvalue \${name} here\nEOT;\n",
				"<?php\n\$s = <<<EOT\nvalue {\$name} here\nEOT;\n",
				false,
			],
			'across lines' => [
				"<?php\n\$s = \"a\n\${b}\n\";\n\$t = 1;",
				"<?php\n\$s = \"a\n{\$b}\n\";\n\$t = 1;",
				false,
			],
			'inside an offset curly' => [
				'<?php $s = "x {$a["${b}"]} y";',
				'<?php $s = "x {$a["{$b}"]} y";',
				false,
			],
		];
	}

	/**
	 * Semicolons after `case` and `default`.
	 *
	 * @return array<string, array{string, string, bool}>
	 *   Source, expected output and whether the dynamic property attribute is on, by case name.
	 */
	public static function labelCases(): array
	{
		return [
			'case and default' => [
				'<?php switch ($a) { case 1; break; default; }',
				'<?php switch ($a) { case 1: break; default: }',
				false,
			],
			'constant and string labels' => [
				"<?php switch (\$a) { case FOO; case 'a;b'; case \$x->y; break; }",
				"<?php switch (\$a) { case FOO: case 'a;b': case \$x->y: break; }",
				false,
			],
			'call and array labels' => [
				'<?php switch ($a) { case f(1, 2); case [1, 2]; case array(3); break; }',
				'<?php switch ($a) { case f(1, 2): case [1, 2]: case array(3): break; }',
				false,
			],
			'ternary in the label' => [
				'<?php switch ($a) { case $b ? 1 : 2; case $b ? $c ? 1 : 2 : 3; break; }',
				'<?php switch ($a) { case $b ? 1 : 2: case $b ? $c ? 1 : 2 : 3: break; }',
				false,
			],
			'short ternary in the label' => [
				'<?php switch ($a) { case $b ?: 2; break; }',
				'<?php switch ($a) { case $b ?: 2: break; }',
				false,
			],
			'label that already ends in a colon' => [
				'<?php switch ($a) { case $b ? 1 : 2: case 3: default: break; }',
				'<?php switch ($a) { case $b ? 1 : 2: case 3: default: break; }',
				false,
			],
			'nested switch' => [
				'<?php switch ($a) { case 1; switch ($b) { case 2; break; default; } break; default; }',
				'<?php switch ($a) { case 1: switch ($b) { case 2: break; default: } break; default: }',
				false,
			],
			'alternative syntax' => [
				'<?php switch ($a): case 1; break; default; endswitch;',
				'<?php switch ($a): case 1: break; default: endswitch;',
				false,
			],
			'label on several lines' => [
				"<?php switch (\$a) {\n\tcase\n\t\tFOO\n\t\t;\n\t\tbreak;\n}",
				"<?php switch (\$a) {\n\tcase\n\t\tFOO\n\t\t:\n\t\tbreak;\n}",
				false,
			],
			'enum cases stay and a switch in an enum method changes' => [
				'<?php enum E1 { case A; case B; public function f($x) { switch ($x) { case 1; break; } } }',
				'<?php enum E1 { case A; case B; public function f($x) { switch ($x) { case 1: break; } } }',
				false,
			],
			'match default and a class constant named default' => [
				'<?php $r = match ($a) { 1 => 2, default => 3 }; $d = Foo::default; $e = Foo::case;',
				'<?php $r = match ($a) { 1 => 2, default => 3 }; $d = Foo::default; $e = Foo::case;',
				false,
			],
		];
	}

	/**
	 * Non-canonical casts.
	 *
	 * @return array<string, array{string, string, bool}>
	 *   Source, expected output and whether the dynamic property attribute is on, by case name.
	 */
	public static function castCases(): array
	{
		return [
			'all four' => [
				'<?php $a = (boolean) $x; $b = (integer) $x; $c = (double) $x; $d = (binary) $x;',
				'<?php $a = (bool) $x; $b = (int) $x; $c = (float) $x; $d = (string) $x;',
				false,
			],
			'inner spaces are dropped' => [
				"<?php \$a = ( boolean )\$x; \$b = (\tinteger  ) \$x;",
				'<?php $a = (bool)$x; $b = (int) $x;',
				false,
			],
			'upper case' => [
				'<?php $a = (BOOLEAN) $x; $b = (Integer) $x;',
				'<?php $a = (bool) $x; $b = (int) $x;',
				false,
			],
			'canonical casts stay' => [
				'<?php $a = (bool) $x; $b = (int) $x; $c = (float) $x; $d = (string) $x; $e = (array) $x; $f = (object) $x;',
				'<?php $a = (bool) $x; $b = (int) $x; $c = (float) $x; $d = (string) $x; $e = (array) $x; $f = (object) $x;',
				false,
			],
			'not a cast' => [
				'<?php $b = "(boolean)"; $c = \'(integer)\'; // (double)',
				'<?php $b = "(boolean)"; $c = \'(integer)\'; // (double)',
				false,
			],
		];
	}

	/**
	 * Dynamic properties.
	 *
	 * @return array<string, array{string, string, bool}>
	 *   Source, expected output and whether the dynamic property attribute is on, by case name.
	 */
	public static function dynamicCases(): array
	{
		$attr = '#[\AllowDynamicProperties]';
		return [
			'class' => ['<?php class D1 {}', "<?php $attr class D1 {}", true],
			'final class' => ['<?php final class D2 {}', "<?php $attr final class D2 {}", true],
			'abstract class' => [
				'<?php abstract class D3 {}',
				"<?php $attr abstract class D3 {}",
				true,
			],
			'class with a parent and interfaces' => [
				'<?php class D4 extends B implements I, J {}',
				"<?php $attr class D4 extends B implements I, J {}",
				true,
			],
			'class after other classes' => [
				"<?php\nclass D5 {}\nclass D6 {}\n",
				"<?php\n$attr class D5 {}\n$attr class D6 {}\n",
				true,
			],
			'class that is not first in the statement' => [
				"<?php\nif (!class_exists('D7')) {\n\tclass D7 {}\n}\n",
				"<?php\nif (!class_exists('D7')) {\n\t$attr class D7 {}\n}\n",
				true,
			],
			'class below a doc comment' => [
				"<?php\n/**\n * Doc.\n */\nclass D8 {}\n",
				"<?php\n/**\n * Doc.\n */\n$attr class D8 {}\n",
				true,
			],
			'class below another attribute' => [
				"<?php\n#[Other]\nfinal class D9 {}\n",
				"<?php\n#[Other]\n$attr final class D9 {}\n",
				true,
			],
			'attribute with a nested bracket' => [
				'<?php #[Other([1, [2]])] class D10 {}',
				"<?php #[Other([1, [2]])] $attr class D10 {}",
				true,
			],
			'already carrying the attribute' => [
				"<?php\n#[\\AllowDynamicProperties]\nclass D11 {}\n",
				"<?php\n#[\\AllowDynamicProperties]\nclass D11 {}\n",
				true,
			],
			'attribute in a group' => [
				"<?php\n#[Other, \\AllowDynamicProperties(), Last]\nclass D12 {}\n",
				"<?php\n#[Other, \\AllowDynamicProperties(), Last]\nclass D12 {}\n",
				true,
			],
			'attribute in an earlier group' => [
				"<?php\n#[\\AllowDynamicProperties]\n#[Other]\nfinal class D13 {}\n",
				"<?php\n#[\\AllowDynamicProperties]\n#[Other]\nfinal class D13 {}\n",
				true,
			],
			'anonymous class' => [
				'<?php $o = new class {};',
				"<?php \$o = new $attr class {};",
				true,
			],
			'anonymous class with arguments and a parent' => [
				'<?php $o = new class(1, 2) extends B {};',
				"<?php \$o = new $attr class(1, 2) extends B {};",
				true,
			],
			'anonymous class with an attribute' => [
				'<?php $o = new #[Other] class {};',
				'<?php $o = new #[Other] class {};',
				true,
			],
			'interface, trait and enum' => [
				'<?php interface I1 {} trait T1 {} enum E2 {} enum E3: string { case A = "a"; }',
				'<?php interface I1 {} trait T1 {} enum E2 {} enum E3: string { case A = "a"; }',
				true,
			],
			'class name constant' => [
				'<?php $a = Foo::class; $c = $x::class; $d = $o->class;',
				'<?php $a = Foo::class; $c = $x::class; $d = $o->class;',
				true,
			],
			'named argument called class' => ['<?php f(class: 1);', '<?php f(class: 1);', true],
			'the option is off' => ['<?php class D14 {}', '<?php class D14 {}', false],
		];
	}

	/**
	 * Source with several forms at once.
	 *
	 * @return array<string, array{string, string, bool}>
	 *   Source, expected output and whether the dynamic property attribute is on, by case name.
	 */
	public static function combinedCases(): array
	{
		return [
			'every form' => [
				"<?php\nclass K1 {\n\tpublic function f(Foo \$a = null, \$b = 1, \$c) {\n\t\t\$s = \"\${a}\";\n\t\tswitch (\$s) { case 1; return (boolean) \$a; default; }\n\t}\n}\n",
				"<?php\n#[\\AllowDynamicProperties] class K1 {\n\tpublic function f(?Foo \$a, \$b, \$c) {\n\t\t\$s = \"{\$a}\";\n\t\tswitch (\$s) { case 1: return (bool) \$a; default: }\n\t}\n}\n",
				true,
			],
		];
	}

	/**
	 * Every case that changes, from every group.
	 *
	 * @return array<string, array{string, string, bool}>
	 *   Source, expected output and whether the dynamic property attribute is on, by case name.
	 */
	public static function allCases(): array
	{
		$all = [];
		$groups = [
			'nullable' => self::nullableCases(),
			'optional' => self::optionalCases(),
			'interpolation' => self::interpolationCases(),
			'label' => self::labelCases(),
			'cast' => self::castCases(),
			'dynamic' => self::dynamicCases(),
			'combined' => self::combinedCases(),
		];
		foreach ($groups as $group => $cases) {
			foreach ($cases as $name => $case) {
				$all[$group . ': ' . $name] = $case;
			}
		}
		return $all;
	}

	/**
	 * Forms the rewriter leaves as written, with the line and reason it lists.
	 *
	 * @return array<string, array{string, int, string}>
	 *   Source, the refused line and the reason, by case name.
	 */
	public static function refusedCases(): array
	{
		return [
			'variable variable in a string' => [
				'<?php $s = "${$a}";',
				1,
				'a variable name given by an expression in a string',
			],
			'call in a string' => [
				"<?php\n\n\$s = \"\${f()}\";",
				3,
				'a variable name given by an expression in a string',
			],
			'spaced name in a string' => [
				'<?php $s = "${ a }";',
				1,
				'a variable name given by an expression in a string',
			],
			'intersection type' => [
				"<?php\nfunction f(\n\tA&B \$x = null\n) {}",
				3,
				'an intersection type cannot be made nullable',
			],
			'intersection type before a required parameter' => [
				'<?php function f(A&B $x = null, $y) {}',
				1,
				'an intersection type cannot be made nullable',
			],
			'readonly class' => [
				"<?php\n\nreadonly class R1 {}",
				3,
				'a readonly class cannot take the AllowDynamicProperties attribute',
			],
			'final readonly class' => [
				'<?php final readonly class R2 {}',
				1,
				'a readonly class cannot take the AllowDynamicProperties attribute',
			],
			'anonymous readonly class' => [
				'<?php $o = new readonly class {};',
				1,
				'a readonly class cannot take the AllowDynamicProperties attribute',
			],
		];
	}

	/**
	 * Source that has nothing to rewrite.
	 *
	 * @return array<string, array{string}>
	 *   Source by case name.
	 */
	public static function untouchedCases(): array
	{
		return [
			'already nullable' => [
				'<?php function f(?Foo $a = null, A|null $b = null, null|A $c = null, mixed $d = null) {}',
			],
			'null type' => ['<?php function f(null $a = null) {}'],
			'untyped null default' => ['<?php function f($a = null) {}'],
			'typed with a default that is not null' => [
				'<?php function f(int $a = 1, Foo $b = Bar::X, array $c = [], string $d = "x") {}',
			],
			'null default written with a namespace separator' => [
				'<?php function f(Foo $a = \null) {}',
			],
			'required parameter' => ['<?php function f(Foo $a, $b) {}'],
			'optional parameters last' => ['<?php function f($a, $b = 1, Foo $c = Bar::X) {}'],
			'call that looks like a parameter list' => [
				'<?php Foo::fn($a = null, $b); $o->function($a = 1, $b);',
			],
			'use function' => ['<?php use function Foo\bar, Foo\baz;'],
			'interpolation that is not dollar brace' => [
				'<?php $a = "{$b} $c"; $e = \'${f}\'; $g = "\${h}";',
			],
			'in comments' => [
				"<?php // case 1; (boolean) \${a}\n/* function f(Foo \$a = null, \$b) {} */\n# (integer)",
			],
			'in a single quoted string' => [
				"<?php \$s = 'case 1; (boolean) function f(Foo \$a = null) {}';",
			],
			'in a heredoc body' => ["<?php\n\$s = <<<'EOT'\n(boolean) \${a} case 1;\nEOT;\n"],
			'html around the code' => ["<p>(boolean) \${a}</p>\n<?php echo 1; ?>\n<p>case 1;</p>"],
			'removed cast' => ['<?php $a = (real) $x;'],
			'canonical syntax' => [
				'<?php function f(?Foo $a, int $b = 1) { switch ($a) { case 1: break; default: } return (bool) $a; }',
			],
		];
	}

	/**
	 * Source that does not tokenize cleanly, with the line reported.
	 *
	 * @return array<string, array{string, int}>
	 *   Source and the line of the first problem by case name.
	 */
	public static function uncleanCases(): array
	{
		return [
			'bad character' => ["<?php\n\$a = (boolean) 1;\n\$b = \x01;", 3],
			'open block comment' => ["<?php\n\$a = (boolean) 1;\n\n/* never closed", 4],
			'open double quoted string' => ["<?php\n(boolean) \$a;\n\$s = \"abc \$d", 3],
			'open plain double quoted string' => ["<?php\n\$s = \"abc\n\n", 2],
			'open single quoted string' => ["<?php\n(boolean) \$a;\n\$s = 'abc", 3],
			'open heredoc' => ["<?php\n(boolean) \$a;\n\$s = <<<EOT\nabc\n", 3],
			'open string inside a curly' => ["<?php\n\$s = \"a {\$b['x} c\";", 2],
		];
	}

	#[DataProvider('allCases')]
	public function testRewritesTheForm(string $source, string $expected, bool $dynamic): void
	{
		$this->assertSame($expected, (new DeprecationRewriter($dynamic))->rewrite($source));
	}

	#[DataProvider('allCases')]
	public function testKeepsTheLineCount(string $source, string $expected, bool $dynamic): void
	{
		$out = (new DeprecationRewriter($dynamic))->rewrite($source);
		$this->assertSame(substr_count($source, "\n"), substr_count($out, "\n"));
	}

	#[DataProvider('allCases')]
	public function testRewritingTwiceEqualsRewritingOnce(
		string $source,
		string $expected,
		bool $dynamic,
	): void {
		$rewriter = new DeprecationRewriter($dynamic);
		$once = $rewriter->rewrite($source);
		$this->assertSame($once, $rewriter->rewrite($once));
	}

	public function testEveryOutputCompilesWithoutAMessage(): void
	{
		$outputs = [];
		foreach (self::allCases() as $name => [$source, , $dynamic]) {
			$outputs[$name] = (new DeprecationRewriter($dynamic))->rewrite($source);
		}
		foreach ($this->lintMany($outputs) as $name => $result) {
			$this->assertSame([0, ''], $result, $name);
		}
	}

	public function testSourceThatChangesIsNotCleanOnPhp85(): void
	{
		if (PHP_VERSION_ID < 80500) {
			$this->markTestSkipped('the messages the cases show are PHP 8.5 behavior');
		}
		$sources = [];
		foreach (self::allCases() as $name => [$source, $expected, $dynamic]) {
			if ($source !== $expected && !$dynamic) {
				$sources[$name] = $source;
			}
		}
		foreach ($this->lintMany($sources) as $name => $result) {
			$this->assertNotSame([0, ''], $result, $name);
		}
	}

	#[DataProvider('untouchedCases')]
	public function testOtherSourceComesBackByteIdentical(string $source): void
	{
		$refused = [];
		$this->assertSame($source, (new DeprecationRewriter())->rewrite($source, $refused));
		$this->assertSame([], $refused);
	}

	#[DataProvider('refusedCases')]
	public function testListsWhatItCannotRewrite(string $source, int $line, string $reason): void
	{
		$refused = [];
		$out = (new DeprecationRewriter())->rewrite($source, $refused);
		$this->assertSame([['line' => $line, 'reason' => $reason]], $refused);
		$this->assertSame($source, $out);
	}

	#[DataProvider('uncleanCases')]
	public function testSourceThatDoesNotTokenizeCleanlyIsReturnedWithARow(
		string $source,
		int $line,
	): void {
		$refused = [];
		$this->assertSame($source, (new DeprecationRewriter())->rewrite($source, $refused));
		$this->assertSame(
			[['line' => $line, 'reason' => 'the file does not tokenize cleanly']],
			$refused,
		);
	}

	public function testNothingAfterHaltCompilerChanges(): void
	{
		$source =
			"<?php\n\$a = (boolean) 1;\n__halt_compiler();\n\$b = (boolean) 2; \"\${c}\" \x01 /* open";
		$expected =
			"<?php\n\$a = (bool) 1;\n__halt_compiler();\n\$b = (boolean) 2; \"\${c}\" \x01 /* open";
		$refused = [];
		$this->assertSame($expected, (new DeprecationRewriter())->rewrite($source, $refused));
		$this->assertSame([], $refused);
	}

	public function testRowsFromSeveralFormsComeInPassOrder(): void
	{
		$source = "<?php\nreadonly class R {}\n\$s = \"\${\$a}\";\nfunction f(A&B \$x = null) {}\n";
		$refused = [];
		(new DeprecationRewriter())->rewrite($source, $refused);
		$this->assertSame([4, 3, 2], array_column($refused, 'line'));
	}

	public function testPromotedNullDefaultBecomesValidCode(): void
	{
		$source = '<?php class P1 { public function __construct(public Foo $x = null) {} }';
		$this->assertNotSame(0, $this->lint($source)[0]);
		$this->assertSame([0, ''], $this->lint((new DeprecationRewriter(false))->rewrite($source)));
	}

	public function testAppendsToTheRefusedRowsAlreadyThere(): void
	{
		$refused = [['line' => 9, 'reason' => 'earlier']];
		(new DeprecationRewriter())->rewrite('<?php readonly class R {}', $refused);
		$this->assertCount(2, $refused);
		$this->assertSame('earlier', $refused[0]['reason']);
	}

	/**
	 * Lints many sources at once, a chunk of processes at a time.
	 *
	 * @param array<string, string> $sources
	 *   PHP source by case name.
	 *
	 * @return array<string, array{int, string}>
	 *   The exit status and the messages of each source, with the `No syntax errors` line dropped.
	 */
	private function lintMany(array $sources): array
	{
		$results = [];
		foreach (array_chunk($sources, 24, true) as $chunk) {
			$running = [];
			foreach ($chunk as $name => $code) {
				$path = (string) tempnam(sys_get_temp_dir(), 'anachron-deprecation');
				file_put_contents($path, $code);
				$command = [
					PHP_BINARY,
					'-d',
					'error_reporting=-1',
					'-d',
					'display_errors=1',
					'-d',
					'log_errors=0',
					'-l',
					$path,
				];
				$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
				$running[$name] = [$process, $pipes, $path];
			}
			foreach ($running as $name => [$process, $pipes, $path]) {
				$text = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
				fclose($pipes[1]);
				fclose($pipes[2]);
				$status = proc_close($process);
				unlink($path);
				$clean = preg_replace('/^No syntax errors detected in .*$/m', '', $text);
				$results[$name] = [$status, trim((string) $clean)];
			}
		}
		return $results;
	}

	/**
	 * Lints a source with every error reported.
	 *
	 * @param string $code
	 *   PHP source.
	 *
	 * @return array{int, string}
	 *   The exit status and the messages, with the `No syntax errors` line dropped.
	 */
	private function lint(string $code): array
	{
		$path = tempnam(sys_get_temp_dir(), 'anachron-deprecation');
		file_put_contents($path, $code);
		$command =
			escapeshellarg(PHP_BINARY) .
			' -d error_reporting=-1 -d display_errors=1 -d log_errors=0 -l ' .
			escapeshellarg($path) .
			' 2>&1';
		exec($command, $output, $status);
		unlink($path);
		$lines = array_filter(
			$output,
			static fn(string $line): bool => !str_starts_with($line, 'No syntax errors detected'),
		);
		return [$status, trim(implode("\n", $lines))];
	}
}

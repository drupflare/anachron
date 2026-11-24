<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Php;

use Drupflare\Anachron\Drupal\CoreReturnTypes;
use Drupflare\Anachron\Php\ReturnTypeRewriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReturnTypeRewriterTest extends TestCase
{
	private const PARAMS = [
		'offsetexists' => '$offset',
		'offsetget' => '$offset',
		'offsetset' => '$offset, $value',
		'offsetunset' => '$offset',
		'normalize' => '$object, $format = NULL, array $context = []',
	];

	/**
	 * Every method of every class in the table.
	 *
	 * @return array<string, array{string, string, string}>
	 *   Class, method and return type, keyed by "class::method".
	 */
	public static function tableRows(): array
	{
		$rows = [];
		foreach (CoreReturnTypes::TYPED as $class => $methods) {
			foreach ($methods as $method => $type) {
				$rows[$class . '::' . $method] = [$class, $method, $type];
			}
		}
		return $rows;
	}

	/**
	 * A body that satisfies a return type.
	 */
	private static function body(string $type): string
	{
		return match ($type) {
			'void' => '$this->x = 1;',
			'bool' => 'return true;',
			'array' => 'return [];',
			'int' => 'return 1;',
			'string' => "return 'a';",
			'mixed' => 'return $this->x;',
			default => 'return new \ArrayIterator([]);',
		};
	}

	/**
	 * A method with no return type, written the way the old code wrote it.
	 */
	private static function untyped(string $method, string $type): string
	{
		$params = self::PARAMS[strtolower($method)] ?? '';
		return "\tpublic function $method($params) {\n\t\t" . self::body($type) . "\n\t}\n";
	}

	private function rewrite(string $code, array $index = [], array &$refusals = []): string
	{
		return CoreReturnTypes::rewriter()->rewrite($code, $index, $refusals);
	}

	#[DataProvider('tableRows')]
	public function testAddsTheTableTypeToAnUntypedMethod(
		string $class,
		string $method,
		string $type,
	): void {
		$source = "<?php\nclass C extends \\$class {\n" . self::untyped($method, $type) . "}\n";
		$params = self::PARAMS[strtolower($method)] ?? '';
		$expected = str_replace("$method($params) {", "$method($params): $type {", $source);

		$this->assertSame($expected, $this->rewrite($source));
	}

	public function testTableComesFromTheConstructor(): void
	{
		$table = new ReturnTypeRewriter(
			['Vendor\Base' => ['Count' => 'int']],
			[
				'Vendor\Mid' => 'Vendor\Base',
			],
		);
		$source =
			"<?php\nnamespace M;\nclass C extends \\Vendor\\Mid {\n" .
			"\tpublic function count() { return 1; }\n}\n";

		$this->assertStringContainsString('count(): int {', $table->rewrite($source));
		$this->assertSame($source, (new ReturnTypeRewriter())->rewrite($source));
	}

	public function testRewrittenTableLintsAndKeepsLineCount(): void
	{
		$source = "<?php\n";
		$n = 0;
		foreach (CoreReturnTypes::TYPED as $class => $methods) {
			$source .= 'class C' . $n++ . " extends \\$class {\n";
			foreach ($methods as $method => $type) {
				$source .= self::untyped($method, $type);
			}
			$source .= "}\n";
		}
		$rewritten = $this->rewrite($source);

		$this->assertNotSame($source, $rewritten);
		$this->assertSame(substr_count($source, "\n"), substr_count($rewritten, "\n"));
		$this->assertSame(0, $this->lint($rewritten));
		$this->assertSame($rewritten, $this->rewrite($rewritten));
	}

	/**
	 * Interface methods with the type PHP's own interface declares.
	 *
	 * @return array<string, array{string, string, string}>
	 *   Interface, method and expected type.
	 */
	public static function interfaceRows(): array
	{
		return [
			'ArrayAccess offsetExists' => ['ArrayAccess', 'offsetExists', 'bool'],
			'ArrayAccess offsetGet' => ['ArrayAccess', 'offsetGet', 'mixed'],
			'ArrayAccess offsetSet' => ['ArrayAccess', 'offsetSet', 'void'],
			'ArrayAccess offsetUnset' => ['ArrayAccess', 'offsetUnset', 'void'],
			'Iterator current' => ['Iterator', 'current', 'mixed'],
			'Iterator key' => ['Iterator', 'key', 'mixed'],
			'Iterator next' => ['Iterator', 'next', 'void'],
			'Iterator rewind' => ['Iterator', 'rewind', 'void'],
			'Iterator valid' => ['Iterator', 'valid', 'bool'],
			'IteratorAggregate getIterator' => ['IteratorAggregate', 'getIterator', '\Traversable'],
			'Countable count' => ['Countable', 'count', 'int'],
			'JsonSerializable jsonSerialize' => ['JsonSerializable', 'jsonSerialize', 'mixed'],
		];
	}

	#[DataProvider('interfaceRows')]
	public function testAddsTheInterfaceTypeWhenNothingTypedIsAbove(
		string $interface,
		string $method,
		string $type,
	): void {
		$source =
			"<?php\nclass C implements \\$interface {\n" . self::untyped($method, $type) . "}\n";
		$params = self::PARAMS[strtolower($method)] ?? '';
		$expected = str_replace("$method($params) {", "$method($params): $type {", $source);

		$this->assertSame($expected, $this->rewrite($source));
	}

	public function testMethodThatIsAlreadyTypedIsReturnedByteIdentical(): void
	{
		$source =
			"<?php\nclass C extends \\Drupal\\Core\\TypedData\\Plugin\\DataType\\ItemList {\n" .
			"\tpublic function count(): int|false { return \$this->n; }\n" .
			"\tpublic function getIterator() : \\Iterator { return new \\ArrayIterator([]); }\n}\n";

		$this->assertSame($source, $this->rewrite($source));
	}

	public function testCountOnAClassThatIsNotCountableStaysUntouched(): void
	{
		$source =
			"<?php\nclass C {\n\tpublic function count() { return 1; }\n" .
			"\tpublic function getIterator() { return []; }\n}\n";
		$refusals = [];

		$this->assertSame($source, $this->rewrite($source, [], $refusals));
		$this->assertSame([], $refusals);
	}

	public function testCountOnAClassWithAnUnresolvedParentIsRefusedByName(): void
	{
		$source =
			"<?php\nnamespace M;\nuse Some\\Base;\nclass C extends Base {\n" .
			"\tpublic function count() { return 1; }\n}\n";
		$refusals = [];

		$this->assertSame($source, $this->rewrite($source, [], $refusals));
		$this->assertCount(1, $refusals);
		$this->assertSame('M\C', $refusals[0]['class']);
		$this->assertSame('count', $refusals[0]['method']);
		$this->assertSame(5, $refusals[0]['line']);
		$this->assertStringContainsString('Some\Base', $refusals[0]['reason']);
	}

	public function testInterfaceTheTableCannotReadIsRefused(): void
	{
		$source =
			"<?php\nclass C implements \\Foo\\SomeInterface {\n" .
			"\tpublic function count() { return 1; }\n}\n";
		$refusals = [];

		$this->assertSame($source, $this->rewrite($source, [], $refusals));
		$this->assertStringContainsString('Foo\SomeInterface', $refusals[0]['reason']);
	}

	public function testParentWithoutTypedAncestorIsNotGuessedFromTheInterface(): void
	{
		$source =
			"<?php\nclass C extends \\Other\\Parent1 implements \\Countable {\n" .
			"\tpublic function count() { return 1; }\n}\n";
		$refusals = [];

		$this->assertSame($source, $this->rewrite($source, [], $refusals));
		$this->assertCount(1, $refusals);
	}

	/**
	 * Bodies a type would reject, with the reason fragment the refusal must carry.
	 *
	 * @return array<string, array{string, string, string}>
	 *   Method source, parent class and reason fragment.
	 */
	public static function inconsistentBodies(): array
	{
		$list = 'Drupal\Core\TypedData\Plugin\DataType\ItemList';
		return [
			'bare return under bool' => [
				'public function offsetExists($o) { if ($o) { return; } return true; }',
				$list,
				'bare return',
			],
			'null literal under int' => [
				'public function count() { return null; }',
				$list,
				'null literal',
			],
			'int literal under bool' => [
				'public function offsetExists($o) { return 1; }',
				$list,
				'int literal',
			],
			'array literal under ArrayIterator' => [
				'public function getIterator() { return []; }',
				$list,
				'array literal',
			],
			'array() literal under ArrayIterator' => [
				'public function getIterator() { return array(1); }',
				$list,
				'array literal',
			],
			'value returned under void' => [
				'public function offsetUnset($o) { return $o; }',
				$list,
				'void',
			],
			'generator under ArrayIterator' => [
				'public function getIterator() { yield 1; }',
				$list,
				'generator',
			],
			'no return at all' => [
				'public function count() { $this->n = 1; }',
				$list,
				'never returns',
			],
			'wrong parameter count' => [
				'public function count($extra) { return 1; }',
				$list,
				'takes 1 parameters',
			],
			'not public' => ['protected function count() { return 1; }', $list, 'not public'],
		];
	}

	#[DataProvider('inconsistentBodies')]
	public function testRefusesAMethodTheTypeWouldBreak(
		string $method,
		string $parent,
		string $reason,
	): void {
		$source = "<?php\nclass C extends \\$parent {\n\t$method\n}\n";
		$refusals = [];

		$this->assertSame($source, $this->rewrite($source, [], $refusals));
		$this->assertCount(1, $refusals);
		$this->assertStringContainsString($reason, $refusals[0]['reason']);
	}

	public function testGeneratorIsAllowedUnderTraversable(): void
	{
		$source =
			"<?php\nclass C implements \\IteratorAggregate {\n" .
			"\tpublic function getIterator() { yield 1; }\n}\n";

		$this->assertStringContainsString('getIterator(): \Traversable {', $this->rewrite($source));
	}

	public function testAThrowOnlyBodyIsAccepted(): void
	{
		$source =
			"<?php\nclass C implements \\Countable {\n" .
			"\tpublic function count() { throw new \\LogicException('no'); }\n}\n";

		$this->assertStringContainsString('count(): int {', $this->rewrite($source));
	}

	public function testReturnsInsideNestedFunctionsAndClassesDoNotCount(): void
	{
		$source =
			"<?php\nclass C implements \\Countable {\n\tpublic function count() {\n" .
			"\t\t\$f = function () { return; };\n\t\t\$g = new class { public function x() { return null; } };\n" .
			"\t\treturn count(\$this->items);\n\t}\n}\n";

		$this->assertStringContainsString('count(): int {', $this->rewrite($source));
	}

	public function testStaticMethodIsUntouched(): void
	{
		$source =
			"<?php\nclass C implements \\Countable {\n" .
			"\tpublic static function count() { return 1; }\n}\n";

		$this->assertSame($source, $this->rewrite($source));
	}

	public function testAnonymousAndNestedClassesAreRewrittenOnTheirOwnChain(): void
	{
		$source =
			"<?php\nnamespace M;\nuse Drupal\\Core\\TypedData\\Plugin\\DataType\\Map;\n" .
			"class Outer {\n\tpublic function count() { return 1; }\n" .
			"\tpublic function make() {\n\t\treturn new class extends Map {\n" .
			"\t\t\tpublic function getIterator() { return new \\ArrayIterator([]); }\n" .
			"\t\t\tpublic function count() { return 2; }\n\t\t};\n\t}\n}\n";

		$rewritten = $this->rewrite($source);

		$this->assertStringContainsString('getIterator(): \ArrayIterator {', $rewritten);
		$this->assertSame(2, substr_count($rewritten, 'count() {'));
		$this->assertSame(0, $this->lint($rewritten));
	}

	public function testCommentsStringsAndHeredocsAreNotRewritten(): void
	{
		$source =
			"<?php\nclass C extends \\Drupal\\Core\\TypedData\\Plugin\\DataType\\ItemList {\n" .
			"\t// public function count() { return 1; }\n\t/* public function getIterator() {} */\n" .
			"\tpublic \$a = 'public function count() { return 1; }';\n" .
			"\tpublic \$b = <<<EOT\npublic function offsetExists(\$o) { return true; }\nEOT;\n}\n";

		$this->assertSame($source, $this->rewrite($source));
	}

	public function testMethodNameIsMatchedWithoutRegardToCase(): void
	{
		$source =
			"<?php\nclass C implements \\Countable {\n\tpublic function COUNT() { return 1; }\n}\n";

		$this->assertStringContainsString('COUNT(): int {', $this->rewrite($source));
	}

	public function testParentIsResolvedThroughImportsAliasesAndGroups(): void
	{
		$base = 'Drupal\Core\TypedData\Plugin\DataType\ItemList';
		$headers = [
			"use $base;\nclass C extends ItemList {",
			"use $base as Base;\nclass C extends Base {",
			"use Drupal\\Core\\TypedData\\Plugin\\DataType\\{Map, ItemList as Base};\nclass C extends Base {",
			"use Drupal\\Core\\TypedData\\Plugin\\DataType;\nclass C extends DataType\\ItemList {",
			"class C extends \\$base {",
		];
		foreach ($headers as $header) {
			$source = "<?php\nnamespace M;\n$header\n\tpublic function count() { return 1; }\n}\n";

			$this->assertStringContainsString('count(): int {', $this->rewrite($source), $header);
		}
	}

	public function testNamespaceRelativeAndSameNamespaceNamesResolve(): void
	{
		$index = [
			'M\Base' => [
				'extends' => 'Drupal\Core\TypedData\Plugin\DataType\Map',
				'implements' => [],
			],
		];
		$relative =
			"<?php\nnamespace M;\nclass C extends namespace\\Base {\n" .
			"\tpublic function getIterator() { return new \\ArrayIterator([]); }\n}\n";
		$plain =
			"<?php\nnamespace M;\nclass C extends Base {\n" .
			"\tpublic function getIterator() { return new \\ArrayIterator([]); }\n}\n";

		$this->assertStringContainsString('): \ArrayIterator {', $this->rewrite($relative, $index));
		$this->assertStringContainsString('): \ArrayIterator {', $this->rewrite($plain, $index));
		$this->assertSame($plain, $this->rewrite($plain));
	}

	public function testChainThroughAClassOfTheSameFileAndThroughTheIndex(): void
	{
		$first =
			"<?php\nnamespace M;\nuse Drupal\\Core\\TypedData\\Plugin\\DataType\\ItemList;\n" .
			"class Parent1 extends ItemList {\n\tpublic function count() { return 1; }\n}\n" .
			"class Child extends Parent1 {\n\tpublic function count() { return 2; }\n}\n";
		$second =
			"<?php\nnamespace M;\nclass Grandchild extends Child {\n" .
			"\tpublic function count() { return 3; }\n}\n";
		$rewriter = CoreReturnTypes::rewriter();
		$index = $rewriter->index($first) + $rewriter->index($second);

		$this->assertSame(2, substr_count($rewriter->rewrite($first), 'count(): int'));
		$this->assertStringContainsString('count(): int {', $rewriter->rewrite($second, $index));
		$this->assertSame($second, $rewriter->rewrite($second));
	}

	public function testClassConstantAndInterfaceDeclarationsAreNotClasses(): void
	{
		$source =
			"<?php\ninterface I { public function count(); }\n" .
			"class C { public function f() { return Foo::class; } }\n";

		$this->assertSame($source, $this->rewrite($source));
	}

	public function testReturnTypeWillChangeDoesNotSatisfyAUserlandParent(): void
	{
		$code =
			"<?php\nclass P { public function count(): int { return 1; } }\n" .
			"class C extends P {\n\t#[\\ReturnTypeWillChange]\n" .
			"\tpublic function count() { return 1; }\n}\necho 'loaded';\n";

		$this->assertStringContainsString('must be compatible', $this->execute($code));
	}

	/**
	 * A reduction of three classes that override ItemList, Map and a module parent.
	 */
	private static function reduction(): string
	{
		return <<<'PHP'
		<?php

		namespace Fixture\Module;

		use Drupal\Core\TypedData\Plugin\DataType\ItemList;
		use Drupal\Core\TypedData\Plugin\DataType\Map;

		class ValuesList extends ItemList
		{
			public function offsetExists($offset)
			{
				return parent::offsetExists($offset);
			}

			public function getIterator()
			{
				return parent::getIterator();
			}

			public function count()
			{
				return parent::count();
			}
		}

		class ChildList extends ValuesList
		{
			public function count()
			{
				return parent::count() + 1;
			}
		}

		class KeysMap extends Map
		{
			public function offsetExists($offset)
			{
				return isset($this->values[$offset]);
			}

			public function getIterator()
			{
				return parent::getIterator();
			}

			public function count()
			{
				return count($this->values);
			}
		}

		echo 'loaded';
		PHP;
	}

	public function testReductionFailsToLoadBeforeAndLoadsAfter(): void
	{
		$before = $this->execute(self::reduction());
		$rewritten = $this->rewrite(self::reduction());
		$after = $this->execute($rewritten);

		$this->assertStringContainsString('must be compatible with', $before);
		$this->assertStringContainsString('ItemList::offsetExists', $before);
		$this->assertSame('loaded', $after);
		$this->assertSame(substr_count(self::reduction(), "\n"), substr_count($rewritten, "\n"));
	}

	public function testMapSubclassOnlyGainsTheIteratorType(): void
	{
		$rewritten = $this->rewrite(self::reduction());
		$map = substr($rewritten, (int) strpos($rewritten, 'class KeysMap'));

		$this->assertStringContainsString('getIterator(): \ArrayIterator', $map);
		$this->assertStringNotContainsString('offsetExists($offset):', $map);
		$this->assertStringNotContainsString('count():', $map);
		$this->assertSame(1, substr_count($rewritten, 'offsetExists($offset): bool'));
	}

	public function testCommandLineCopiesAndRewritesAModuleWithoutTouchingTheSource(): void
	{
		$root = sys_get_temp_dir() . '/anachron-rt-' . bin2hex(random_bytes(4));
		mkdir($root . '/src', 0777, true);
		file_put_contents($root . '/src/Values.php', self::reduction());
		file_put_contents(
			$root . '/src/Next.php',
			"<?php\nnamespace Fixture\\Module;\n" .
				"class Next extends ChildList {\n\tpublic function count() { return 5; }\n}\n",
		);
		file_put_contents($root . '/notes.txt', "public function count() {}\n");
		$out = $root . '-out';

		$command =
			escapeshellarg(PHP_BINARY) .
			' ' .
			escapeshellarg(dirname(__DIR__, 3) . '/bin/rewrite-return-types.php') .
			' ' .
			escapeshellarg($root) .
			' ' .
			escapeshellarg($out) .
			' 2>&1';
		exec($command, $lines, $status);
		$report = json_decode(implode("\n", $lines), true);
		$second = [];
		exec($command, $second, $reuse);

		$this->assertSame(0, $status);
		$this->assertSame(['src/Next.php', 'src/Values.php'], $report['changed']);
		$this->assertSame([], $report['refusals']);
		$this->assertSame(self::reduction(), file_get_contents($root . '/src/Values.php'));
		$this->assertStringContainsString(
			'count(): int',
			(string) file_get_contents($out . '/src/Next.php'),
		);
		$this->assertSame("public function count() {}\n", file_get_contents($out . '/notes.txt'));
		$this->assertSame(2, $reuse);

		foreach (
			[
				$root . '/src/Values.php',
				$root . '/src/Next.php',
				$root . '/notes.txt',
				$root . '/src',
				$root,
			]
			as $path
		) {
			is_dir($path) ? rmdir($path) : unlink($path);
		}
		foreach (
			[
				$out . '/src/Values.php',
				$out . '/src/Next.php',
				$out . '/notes.txt',
				$out . '/src',
				$out,
			]
			as $path
		) {
			is_dir($path) ? rmdir($path) : unlink($path);
		}
	}

	/**
	 * A normalizer class around a method body and declared type.
	 */
	private static function normalizer(
		string $body,
		string $declared = 'ArrayObject|array|string|int|float|bool|null',
		string $extends = 'FieldItemNormalizer',
	): string {
		return "<?php\nnamespace M;\nuse ArrayObject;\n" .
			"use Drupal\\serialization\\Normalizer\\FieldItemNormalizer;\n" .
			"class N extends $extends {\n" .
			"\tpublic function normalize(\$object, \$format = NULL, array \$context = []): $declared {\n" .
			$body .
			"\n\t}\n}\n";
	}

	private const VALUES_BODY =
		"\t\t\$values = parent::normalize(\$object, \$format, \$context);\n" .
		"\t\t\$values['a'] = \$this->serializer->decode(\$values['a'], 'json');\n" .
		"\t\tif (isset(\$values['b'])) {\n\t\t\t\$values['b'] = 1;\n\t\t}\n\t\treturn \$values;";

	public function testNarrowsAUnionToTheParentTypeWhenEveryReturnIsShownToBeIt(): void
	{
		$source = self::normalizer(self::VALUES_BODY);
		$refusals = [];

		$rewritten = $this->rewrite($source, [], $refusals);

		$this->assertSame(
			str_replace('ArrayObject|array|string|int|float|bool|null', 'array', $source),
			$rewritten,
		);
		$this->assertSame([], $refusals);
		$this->assertSame(substr_count($source, "\n"), substr_count($rewritten, "\n"));
		$this->assertSame($rewritten, $this->rewrite($rewritten));
		$this->assertSame(0, $this->lint($rewritten));
	}

	public function testNarrowedNormalizerLoadsWhereTheOriginalIsAFatal(): void
	{
		$source = self::normalizer(self::VALUES_BODY) . "echo 'loaded';\n";

		$this->assertStringContainsString('must be compatible', $this->execute($source));
		$this->assertSame('loaded', $this->execute($this->rewrite($source)));
	}

	/**
	 * Declared types wider than `array`, each narrowed to it.
	 *
	 * @return array<string, array{string}>
	 *   Declared type, keyed by case name.
	 */
	public static function widerTypes(): array
	{
		return [
			'full union' => ['ArrayObject|array|string|int|float|bool|null'],
			'array or false' => ['array|false'],
			'nullable' => ['?array'],
			'mixed' => ['mixed'],
			'leading backslash and case' => ['\ArrayObject|ARRAY'],
		];
	}

	#[DataProvider('widerTypes')]
	public function testNarrowsEachWiderDeclaredType(string $declared): void
	{
		$source = self::normalizer("\t\treturn [];", $declared);

		$this->assertSame(self::normalizer("\t\treturn [];", 'array'), $this->rewrite($source));
	}

	/**
	 * Return expressions that are provably an array.
	 *
	 * @return array<string, array{string}>
	 *   The body of a method, keyed by case name.
	 */
	public static function provableReturns(): array
	{
		return [
			'short literal' => ["\t\treturn ['a' => [1, 2]];"],
			'array keyword' => ["\t\treturn array('a' => 1);"],
			'cast of a variable' => ["\t\treturn (array) \$object;"],
			'cast of a property chain' => ["\t\treturn (array) \$object->items['a'];"],
			'core array function' => ["\t\treturn array_merge(\$context, ['a' => 1]);"],
			'rooted core array function' => ["\t\treturn \\array_values(\$context);"],
			'parent call' => ["\t\treturn parent::normalize(\$object, \$format, \$context);"],
			'several returns' => [
				"\t\tif (\$format) {\n\t\t\treturn [];\n\t\t}\n\t\treturn array_keys(\$context);",
			],
			'variable from a literal then elements' => [
				"\t\t\$out = [];\n\t\t\$out[] = 1;\n\t\t\$out['b'] = \$object;\n\t\treturn \$out;",
			],
			'variable assigned twice from provable values' => [
				"\t\t\$out = [];\n\t\tif (\$format) {\n\t\t\t\$out = array_values(\$context);\n\t\t}\n\t\treturn \$out;",
			],
			'throw as the last statement' => [
				"\t\tif (\$format) {\n\t\t\treturn [];\n\t\t}\n\t\tthrow new \\LogicException('no');",
			],
			'nested closure with its own returns' => [
				"\t\t\$f = function () {\n\t\t\treturn null;\n\t\t};\n\t\treturn [];",
			],
		];
	}

	#[DataProvider('provableReturns')]
	public function testNarrowsWhenTheBodyIsProvablyAnArray(string $body): void
	{
		$refusals = [];
		$rewritten = $this->rewrite(self::normalizer($body), [], $refusals);

		$this->assertSame(self::normalizer($body, 'array'), $rewritten);
		$this->assertSame([], $refusals);
	}

	/**
	 * Bodies that cannot be shown to return an array, with the reason fragment.
	 *
	 * @return array<string, array{string, string}>
	 *   Body and a fragment of the refusal, keyed by case name.
	 */
	public static function unprovableReturns(): array
	{
		return [
			'null' => ["\t\treturn null;", 'line 7'],
			'a string literal' => ["\t\treturn 'a';", 'line 7'],
			'bare return' => ["\t\treturn;", 'bare return'],
			'a property' => ["\t\treturn \$this->items;", 'line 7'],
			'a call that may not give an array' => [
				"\t\treturn \$this->build(\$object);",
				'line 7',
			],
			'a parameter' => ["\t\treturn \$object;", 'is a parameter'],
			'cast followed by an operator' => ["\t\treturn (array) \$object . 'a';", 'line 7'],
			'cast of a call with an operator' => [
				"\t\treturn (array) \$a + \$b ? 1 : 2;",
				'line 7',
			],
			'element of a literal' => ["\t\treturn [1][0];", 'line 7'],
			'literal with an operator after' => ["\t\treturn [1] + \$context['x'];", 'line 7'],
			'array function that is not on the list' => [
				"\t\treturn array_pop(\$context);",
				'line 7',
			],
			'a method named like a core function' => [
				"\t\treturn \$this->array_merge(\$context);",
				'line 7',
			],
			'variable from an unknown call' => [
				"\t\t\$v = \$this->load();\n\t\treturn \$v;",
				'assigned a value not shown',
			],
			'variable never assigned' => ["\t\treturn \$v;", 'never assigned'],
			'variable passed to a function' => [
				"\t\t\$v = [];\n\t\tpreg_match('/a/', 'a', \$v);\n\t\treturn \$v;",
				'cannot follow',
			],
			'variable reassigned from something unknown' => [
				"\t\t\$v = [];\n\t\t\$v = \$this->x;\n\t\treturn \$v;",
				'assigned a value not shown',
			],
			'variable appended to a string' => [
				"\t\t\$v = [];\n\t\t\$v .= 'a';\n\t\treturn \$v;",
				'cannot follow',
			],
			'variable under foreach by reference' => [
				"\t\t\$v = [];\n\t\tforeach (\$v as &\$x) {\n\t\t}\n\t\treturn \$v;",
				'cannot follow',
			],
			'a second return that is unknown' => [
				"\t\tif (\$format) {\n\t\t\treturn \$this->x;\n\t\t}\n\t\treturn [];",
				'line 8',
			],
			'a body that can end without a return' => [
				"\t\tif (\$format) {\n\t\t\treturn [];\n\t\t}",
				'can end without a return',
			],
			'a body with only a throw' => [
				"\t\tthrow new \\LogicException('no');",
				'no return statement',
			],
			'a generator' => ["\t\tyield 1;\n\t\treturn [];", 'generator'],
		];
	}

	#[DataProvider('unprovableReturns')]
	public function testRefusesToNarrowWhenAReturnIsNotShownToBeAnArray(
		string $body,
		string $reason,
	): void {
		$source = self::normalizer($body);
		$refusals = [];

		$this->assertSame($source, $this->rewrite($source, [], $refusals));
		$this->assertCount(1, $refusals);
		$this->assertSame('normalize', $refusals[0]['method']);
		$this->assertSame(6, $refusals[0]['line']);
		$this->assertStringContainsString(
			'ArrayObject|array|string|int|float|bool|null',
			$refusals[0]['reason'],
		);
		$this->assertStringContainsString($reason, $refusals[0]['reason']);
	}

	public function testDoesNotTrustAParentCallThroughAClassOfTheModule(): void
	{
		$source =
			"<?php\nnamespace M;\nuse Drupal\\serialization\\Normalizer\\FieldItemNormalizer;\n" .
			"class Mid extends FieldItemNormalizer {\n}\n" .
			"class N extends Mid {\n\tpublic function normalize(\$o, \$f = NULL, array \$c = []): array|string {\n" .
			"\t\treturn parent::normalize(\$o, \$f, \$c);\n\t}\n}\n";
		$refusals = [];

		$this->assertSame($source, $this->rewrite($source, [], $refusals));
		$this->assertCount(1, $refusals);
		$this->assertStringContainsString('not shown to be array', $refusals[0]['reason']);
	}

	public function testLeavesADeclaredTypeThatIsNotAWiderSupertype(): void
	{
		$same = self::normalizer("\t\treturn null;", 'array');
		$narrower = self::normalizer("\t\treturn null;", 'int');
		$unrelated = self::normalizer("\t\treturn null;", 'string|null');
		$unknownParent = self::normalizer("\t\treturn null;", 'array|string', 'Other\\Base');
		$wrongArity = str_replace(
			'array $context = []',
			'array $context = [], $extra = 1',
			self::normalizer("\t\treturn null;"),
		);
		$protectedMethod = str_replace(
			'public function',
			'protected function',
			self::normalizer("\t\treturn null;"),
		);
		$intersection = self::normalizer("\t\treturn null;", '(A&B)|array');

		foreach (
			[
				$same,
				$narrower,
				$unrelated,
				$unknownParent,
				$wrongArity,
				$protectedMethod,
				$intersection,
			]
			as $source
		) {
			$refusals = [];

			$this->assertSame($source, $this->rewrite($source, [], $refusals), $source);
			$this->assertSame([], $refusals, $source);
		}
	}

	public function testNarrowsOtherScalarParentTypes(): void
	{
		$table = new ReturnTypeRewriter([
			'Vendor\Base' => ['count' => 'int', 'jsonSerialize' => 'string'],
		]);
		$wide =
			"<?php\nclass C extends \\Vendor\\Base {\n" .
			"\tpublic function count(): int|string { return 1; }\n" .
			"\tpublic function jsonSerialize(): string|null { return (string) \$this->a; }\n}\n";
		$refused =
			"<?php\nclass C extends \\Vendor\\Base {\n" .
			"\tpublic function count(): int|string { return '1'; }\n}\n";
		$refusals = [];

		$this->assertSame(
			"<?php\nclass C extends \\Vendor\\Base {\n" .
				"\tpublic function count(): int { return 1; }\n" .
				"\tpublic function jsonSerialize(): string { return (string) \$this->a; }\n}\n",
			$table->rewrite($wide),
		);
		$this->assertSame($refused, $table->rewrite($refused, [], $refusals));
		$this->assertCount(1, $refusals);
	}

	/**
	 * Runs PHP source in a child process against the installed core.
	 *
	 * @param string $code
	 *   Source to run.
	 *
	 * @return string
	 *   The process output.
	 */
	private function execute(string $code): string
	{
		$file = tempnam(sys_get_temp_dir(), 'anachron-rt');
		$script =
			"<?php\n\$loader = require " .
			var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) .
			";\n\$loader->addPsr4('Drupal\\\\serialization\\\\', " .
			var_export(
				dirname(__DIR__, 3) . '/vendor/drupal/core/modules/serialization/src',
				true,
			) .
			");\nrequire " .
			var_export($file, true) .
			";\n";
		$runner = tempnam(sys_get_temp_dir(), 'anachron-run');
		file_put_contents($file, $code);
		file_put_contents($runner, $script);
		exec(
			escapeshellarg(PHP_BINARY) .
				' -d display_errors=1 ' .
				escapeshellarg($runner) .
				' 2>&1',
			$lines,
		);
		unlink($file);
		unlink($runner);
		return trim(implode("\n", $lines));
	}

	private function lint(string $code): int
	{
		$path = tempnam(sys_get_temp_dir(), 'anachron-return');
		file_put_contents($path, $code);
		exec(
			escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1',
			$output,
			$status,
		);
		unlink($path);
		return $status;
	}
}

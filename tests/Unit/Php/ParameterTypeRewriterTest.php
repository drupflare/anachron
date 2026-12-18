<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Php;

use Drupflare\Anachron\Php\ParameterTypeRewriter;
use PHPUnit\Framework\TestCase;

final class ParameterTypeRewriterTest extends TestCase
{
	private const BASE = <<<'PHP'
	<?php
	namespace Mod\Form;

	use Core\FormBase;
	use Core\StateInterface;

	abstract class ObjectFormBase extends FormBase {
		public function buildForm(array $form, StateInterface $state, $attributes = NULL) {}
		protected function widen(&$by_ref, $typed, $loose) {}
		private function secret($x) {}
		public function __construct($thing) {}
	}
	PHP;

	/**
	 * Runs the rewriter over a base file and a child file as `rewrite-syntax.php` does.
	 *
	 * @param list<string> $others
	 */
	private function rewritten(string $child, array $others = [self::BASE]): string
	{
		$rewriter = new ParameterTypeRewriter();
		$index = [];
		foreach ([...$others, $child] as $code) {
			$index += $rewriter->index($code);
		}
		return $rewriter->rewrite($child, $index);
	}

	public function testAChildParameterTypeTheParentLeavesOutIsDropped(): void
	{
		$child = <<<'PHP'
		<?php
		namespace Mod\Form;

		use Core\NodeTypeInterface;
		use Core\StateInterface;

		class ClassForm extends ObjectFormBase {
			public function buildForm(array $form, StateInterface $state, NodeTypeInterface $node_type = NULL) {}
		}
		PHP;

		self::assertStringContainsString(
			'buildForm(array $form, StateInterface $state, $node_type = NULL)',
			$this->rewritten($child),
		);
	}

	public function testANullableAndAUnionTypeAreDroppedWithTheirSpace(): void
	{
		$child = <<<'PHP'
		<?php
		namespace Mod\Form;

		class A extends ObjectFormBase {
			public function buildForm(array $form, $state, ?Bar $attributes = null) {}
			protected function widen(&$by_ref, int|string $typed, array &$loose) {}
		}
		PHP;

		$out = $this->rewritten($child);

		self::assertStringContainsString('$state, $attributes = null)', $out);
		self::assertStringContainsString('widen(&$by_ref, $typed, &$loose)', $out);
	}

	public function testATypeTheParentDeclaresIsLeftAlone(): void
	{
		$child = <<<'PHP'
		<?php
		namespace Mod\Form;

		class A extends ObjectFormBase {
			public function buildForm(array $form, StateInterface $state, $attributes = NULL) {}
			protected function widen(&$by_ref, $typed, $loose) {}
		}
		PHP;

		self::assertSame($child, $this->rewritten($child));
	}

	public function testAGrandchildFollowsTheRootEvenWhenTheMiddleClassNarrowed(): void
	{
		$middle = <<<'PHP'
		<?php
		namespace Mod\Form;

		class Middle extends ObjectFormBase {
			public function buildForm(array $form, StateInterface $state, Bar $attributes = NULL) {}
		}
		PHP;
		$grandchild = <<<'PHP'
		<?php
		namespace Other;

		use Mod\Form\Middle;

		class Leaf extends Middle {
			public function buildForm(array $form, $state, Baz $attributes = NULL) {}
		}
		PHP;

		self::assertStringContainsString(
			'$state, $attributes = NULL)',
			$this->rewritten($grandchild, [self::BASE, $middle]),
		);
	}

	public function testAnInterfaceMethodWithNoTypeAlsoWidensTheImplementation(): void
	{
		$interface = <<<'PHP'
		<?php
		namespace Mod;

		interface Handler {
			public function handle($event);
		}
		PHP;
		$child = <<<'PHP'
		<?php
		namespace Mod;

		class Impl implements Handler {
			public function handle(Event $event) {}
		}
		PHP;

		self::assertStringContainsString('handle($event)', $this->rewritten($child, [$interface]));
	}

	public function testAPrivateMethodAConstructorAndAParentOutsideTheTreeAreLeftAlone(): void
	{
		$child = <<<'PHP'
		<?php
		namespace Mod\Form;

		class A extends ObjectFormBase {
			public function __construct(Foo $thing) {}
			private function secret(Foo $x) {}
		}
		class B extends \Elsewhere\Unknown {
			public function buildForm(array $form, Foo $state) {}
		}
		PHP;

		self::assertSame($child, $this->rewritten($child));
	}

	public function testTheLineCountDoesNotChangeWhenATypeSpansLines(): void
	{
		$child =
			"<?php\nnamespace Mod\\Form;\nclass A extends ObjectFormBase {\n" .
			"\tpublic function buildForm(array \$form, \$state, Foo\n\t\t\$attributes = NULL) {}\n}\n";

		self::assertSame(substr_count($child, "\n"), substr_count($this->rewritten($child), "\n"));
	}

	public function testAnAliasedImportResolvesToTheParent(): void
	{
		$child = <<<'PHP'
		<?php
		namespace Elsewhere;

		use Mod\Form\ObjectFormBase as BaseForm;

		class A extends BaseForm {
			public function buildForm(array $form, $state, Foo $attributes = NULL) {}
		}
		PHP;

		self::assertStringContainsString('$state, $attributes = NULL)', $this->rewritten($child));
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Unit\Php;

use Drupflare\Anachron\Php\CollisionRenamer;
use PHPUnit\Framework\TestCase;

final class CollisionRenamerTest extends TestCase
{
	/**
	 * Renames one name in one file and returns the source with the renamed and refused lists.
	 *
	 * @param string $source
	 *   PHP source of the module file.
	 * @param array<int, string> $names
	 *   Function names to rename.
	 *
	 * @return array{string, array<int, array<string, mixed>>, array<int, array<string, mixed>>}
	 */
	private function renameOne(string $source, array $names = ['views_theme']): array
	{
		$renamed = [];
		$refused = [];
		$out = (new CollisionRenamer())->rename(
			['m.module' => $source],
			$names,
			$renamed,
			$refused,
		);
		return [$out['m.module'], $renamed, $refused];
	}

	public function testRenamesDeclarationAndPlainCall(): void
	{
		[$out, $renamed] = $this->renameOne("<?php\nfunction views_theme() {}\nviews_theme();\n");
		$this->assertSame(
			"<?php\nfunction anachron_views_theme() {}\nanachron_views_theme();\n",
			$out,
		);
		$this->assertSame(['declaration', 'call'], array_column($renamed, 'kind'));
	}

	public function testRenamesWithTheCaseItWasWrittenIn(): void
	{
		[$out] = $this->renameOne("<?php\nfunction VIEWS_THEME() {}\nViews_Theme();\n");
		$this->assertSame(
			"<?php\nfunction anachron_VIEWS_THEME() {}\nanachron_Views_Theme();\n",
			$out,
		);
	}

	public function testRenamesAReferenceReturningDeclaration(): void
	{
		[$out] = $this->renameOne("<?php\nfunction &views_theme() {}\n");
		$this->assertSame("<?php\nfunction &anachron_views_theme() {}\n", $out);
	}

	public function testRenamesACallWithSpaceAndNewlineBeforeTheParenthesis(): void
	{
		[$out] = $this->renameOne("<?php\nviews_theme\n(\n);\n");
		$this->assertSame("<?php\nanachron_views_theme\n(\n);\n", $out);
	}

	public function testRenamesAGlobalQualifiedCall(): void
	{
		[$out] = $this->renameOne("<?php\n\\views_theme();\n");
		$this->assertSame("<?php\n\\anachron_views_theme();\n", $out);
	}

	public function testLeavesOtherFunctionsAlone(): void
	{
		$source = "<?php\nfunction views_get_view() {}\nviews_get_view();\n";
		[$out, $renamed] = $this->renameOne($source);
		$this->assertSame($source, $out);
		$this->assertSame([], $renamed);
	}

	public function testLeavesMethodsPropertiesAndClassConstantsAlone(): void
	{
		$source = <<<'PHP'
		<?php
		class A {
			const views_theme = 1;
			public $views_theme;
			public function views_theme() {}
			public function run() {
				$this->views_theme();
				$a?->views_theme();
				A::views_theme();
				new views_theme();
			}
		}
		PHP;
		[$out, $renamed] = $this->renameOne($source);
		$this->assertSame($source, $out);
		$this->assertSame([], $renamed);
	}

	public function testRenamesAFunctionThatFollowsAClassBody(): void
	{
		[$out, $renamed] = $this->renameOne(
			"<?php\nclass A { public function views_theme() {} }\nfunction views_theme() {}\n",
		);
		$this->assertSame(
			"<?php\nclass A { public function views_theme() {} }\nfunction anachron_views_theme() {}\n",
			$out,
		);
		$this->assertSame(['declaration'], array_column($renamed, 'kind'));
		$this->assertSame([3], array_column($renamed, 'line'));
	}

	public function testLeavesNamespacedCallsAlone(): void
	{
		$source = "<?php\nFoo\\views_theme();\n";
		[$out, $renamed] = $this->renameOne($source);
		$this->assertSame($source, $out);
		$this->assertSame([], $renamed);
	}

	public function testLeavesCommentsAndVariablesAlone(): void
	{
		$source = "<?php\n// views_theme() is old\n/** views_theme() */\n\$views_theme = 1;\n";
		[$out, $renamed] = $this->renameOne($source);
		$this->assertSame($source, $out);
		$this->assertSame([], $renamed);
	}

	public function testRenamesAStringThatNamesTheFunction(): void
	{
		$source =
			"<?php\nif (function_exists('views_theme')) {\n" .
			"\tcall_user_func(\"views_theme\");\n}\n";
		[$out, $renamed, $refused] = $this->renameOne($source);
		$this->assertSame(
			"<?php\nif (function_exists('anachron_views_theme')) {\n" .
				"\tcall_user_func(\"anachron_views_theme\");\n}\n",
			$out,
		);
		$this->assertSame(['string', 'string'], array_column($renamed, 'kind'));
		$this->assertSame([2, 3], array_column($renamed, 'line'));
		$this->assertSame([], $refused);
	}

	public function testLeavesAStringThatOnlyContainsTheName(): void
	{
		$source = "<?php\necho 'views_theme_extra', 'x views_theme', 'views_theme ';\n";
		[$out, $renamed] = $this->renameOne($source);
		$this->assertSame($source, $out);
		$this->assertSame([], $renamed);
	}

	public function testLeavesAStringInADispatcherCall(): void
	{
		$dispatchers = [
			'module_invoke',
			'module_invoke_all',
			'module_implements',
			'module_hook',
			'drupal_alter',
		];
		$calls = [
			"module_invoke_all('views_theme');",
			"module_invoke('views', 'views_theme');",
			"module_implements('views_theme');",
			"module_hook('views', 'views_theme');",
			"drupal_alter('views_theme', \$data);",
			"MODULE_INVOKE_ALL('views_theme');",
		];
		foreach ($calls as $call) {
			$source = "<?php\n$call\n";
			$renamed = [];
			$refused = [];
			$out = (new CollisionRenamer('anachron_', $dispatchers))->rename(
				['m.module' => $source],
				['views_theme'],
				$renamed,
				$refused,
			);
			$this->assertSame($source, $out['m.module'], $call);
			$this->assertSame(
				'hook name passed to a hook dispatcher',
				$refused[0]['reason'] ?? null,
				$call,
			);
		}
	}

	public function testRenamesAStringInACallNestedInADispatcherCall(): void
	{
		$source = "<?php\nmodule_invoke_all(foo('views_theme'));\n";
		$renamed = [];
		$out = (new CollisionRenamer('anachron_', ['module_invoke_all']))->rename(
			['m.module' => $source],
			['views_theme'],
			$renamed,
		);
		$this->assertSame(
			"<?php\nmodule_invoke_all(foo('anachron_views_theme'));\n",
			$out['m.module'],
		);
	}

	public function testRenamesTheTwelveStringCallablesFromViews(): void
	{
		$source = <<<'PHP'
		<?php
		'#element_validate' => array('views_element_validate_tags'),
		'#submit' => array('views_ui_nojs_submit'),
		'#process' => array_merge(array('views_ui_add_limited_validation'), element_info_property('submit', '#process', array())),
		'#after_build' => array_merge(element_info_property('submit', '#after_build', array()), array('views_ui_add_ajax_wrapper')),
		$triggering_element['#ajax']['callback'] = 'views_ui_ajax_update_form';
		'#process' => array_merge(array('views_ui_form_button_was_clicked'), element_info_property('submit', '#process', array())),
		$form['buttons']['submit']['#process'] = array_merge(array('views_ui_form_button_was_clicked'), element_info_property('submit', '#process', array()));
		array_filter($views, 'views_view_is_enabled');
		array_filter($views, 'views_view_is_disabled');
		module_invoke_all('views_invalidate_cache', $cid);
		'callback' => 'views_invalidate_cache',
		$types['views'] = 'views_invalidate_cache';

		PHP;
		$renamed = [];
		$refused = [];
		$out = (new CollisionRenamer('anachron_', ['module_invoke_all']))->rename(
			['views.module' => $source],
			[
				'views_element_validate_tags',
				'views_ui_nojs_submit',
				'views_ui_add_limited_validation',
				'views_ui_add_ajax_wrapper',
				'views_ui_ajax_update_form',
				'views_ui_form_button_was_clicked',
				'views_view_is_enabled',
				'views_view_is_disabled',
				'views_invalidate_cache',
			],
			$renamed,
			$refused,
		);
		$this->assertSame(
			11,
			count(array_filter($renamed, fn(array $r): bool => $r['kind'] === 'string')),
		);
		$this->assertSame([11], array_column($refused, 'line'));
		$this->assertSame(
			substr_count($source, 'views_'),
			substr_count($out['views.module'], 'anachron_views_') + 1,
		);
		$this->assertStringContainsString(
			"module_invoke_all('views_invalidate_cache', \$cid);",
			$out['views.module'],
		);
		$this->assertStringContainsString(
			"'callback' => 'anachron_views_invalidate_cache',",
			$out['views.module'],
		);
	}

	public function testRefusesAnImportOfTheFunction(): void
	{
		$source = "<?php\nnamespace App;\nuse function views_theme;\n";
		[$out, , $refused] = $this->renameOne($source);
		$this->assertSame($source, $out);
		$this->assertSame(
			[['file' => 'm.module', 'line' => 3, 'reason' => 'import of a renamed function']],
			$refused,
		);
	}

	public function testRenamesAcrossFilesOfOneModule(): void
	{
		$renamed = [];
		$out = (new CollisionRenamer('x_'))->rename(
			[
				'views.module' => "<?php\nfunction views_theme() {}\n",
				'includes/view.inc' => "<?php\nfunction view_run() { views_theme(); }\n",
			],
			['views_theme'],
			$renamed,
		);
		$this->assertSame("<?php\nfunction x_views_theme() {}\n", $out['views.module']);
		$this->assertSame(
			"<?php\nfunction view_run() { x_views_theme(); }\n",
			$out['includes/view.inc'],
		);
		$this->assertSame(['views.module', 'includes/view.inc'], array_column($renamed, 'file'));
	}

	public function testKeepsTheLineCount(): void
	{
		$source = "<?php\nfunction views_theme() {\n\treturn views_theme(\n\t);\n}\n";
		[$out] = $this->renameOne($source);
		$this->assertSame(substr_count($source, "\n"), substr_count($out, "\n"));
	}

	public function testRenamesAConcatenatedPrefixThatStartsARenamedName(): void
	{
		[$out, $renamed] = $this->renameOne(
			"<?php\nfunction views_schema_6000() {}\nif (function_exists('views_schema_' . \$i)) {}\n\$f = 'views_schema_' . \$n;\n",
			['views_schema_6000'],
		);
		$this->assertStringContainsString("function_exists('anachron_views_schema_' . \$i)", $out);
		$this->assertStringContainsString("\$f = 'anachron_views_schema_' . \$n;", $out);
		$this->assertSame(['declaration', 'string', 'string'], array_column($renamed, 'kind'));
	}

	public function testLeavesPrefixesThatAreTooShortBareOrNotConcatenated(): void
	{
		$source =
			"<?php\nfunction views_schema_6000() {}\n\$a = 'views_' . \$x;\n\$b = 'views_schema_';\n\$c = 'other_thing_' . \$x;\n\$d = 'views_schema_' + 1;\n";
		[$out] = $this->renameOne($source, ['views_schema_6000']);
		$this->assertSame(
			str_replace(
				'function views_schema_6000',
				'function anachron_views_schema_6000',
				$source,
			),
			$out,
		);
	}

	public function testReturnsTheSourceUnchangedWhenNothingMatches(): void
	{
		$source = "<?php\necho 'hello';\n";
		[$out, $renamed, $refused] = $this->renameOne($source);
		$this->assertSame($source, $out);
		$this->assertSame([], $renamed);
		$this->assertSame([], $refused);
	}

	public function testForwardRoutesCallsAndExactStringsOnly(): void
	{
		$source =
			"<?php\n\$a = views_schema_6000();\n\\views_schema_6000();\n\$b = 'views_schema_6000';\n\$c = 'views_schema_' . \$x;\n";
		$renamed = [];
		$refused = [];
		$out = (new CollisionRenamer('anachron_via_', [], true))->rename(
			['m.module' => $source],
			['views_schema_6000'],
			$renamed,
			$refused,
		);
		$this->assertSame(
			"<?php\n\$a = anachron_via_views_schema_6000();\n\\anachron_via_views_schema_6000();\n\$b = 'anachron_via_views_schema_6000';\n\$c = 'views_schema_' . \$x;\n",
			$out['m.module'],
		);
		$this->assertSame(['call', 'call', 'string'], array_column($renamed, 'kind'));
		$this->assertSame([], $refused);
	}

	public function testForwardKeepsADeclarationAndRefusesAnImport(): void
	{
		$source = "<?php\nfunction views_theme() {}\nuse function views_theme;\n";
		$renamed = [];
		$refused = [];
		$out = (new CollisionRenamer('anachron_via_', [], true))->rename(
			['m.module' => $source],
			['views_theme'],
			$renamed,
			$refused,
		);
		$this->assertSame($source, $out['m.module']);
		$this->assertSame([], $renamed);
		$this->assertSame(['import of a renamed function'], array_column($refused, 'reason'));
	}
}

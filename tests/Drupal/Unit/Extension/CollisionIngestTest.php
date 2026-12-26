<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupflare\Anachron\Drupal\Extension\CollisionIngest;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class CollisionIngestTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$base = sys_get_temp_dir() . '/anachron-ingest-test-' . bin2hex(random_bytes(4));
		mkdir($base . '/tests', 0777, true);
		$this->dir = (string) realpath($base);
		file_put_contents(
			$this->dir . '/anachron_views.module',
			"<?php\nfunction views_theme() {}\n",
		);
		file_put_contents($this->dir . '/tests/views.test', "<?php\nfunction views_theme() {}\n");
	}

	protected function tearDown(): void
	{
		unlink($this->dir . '/tests/views.test');
		unlink($this->dir . '/anachron_views.module');
		rmdir($this->dir . '/tests');
		rmdir($this->dir);
	}

	public function testRenamesTheCollidingFunctionsInPlaceAndLeavesTestsAlone(): void
	{
		$report = CollisionIngest::apply($this->dir, ['views_theme']);
		self::assertSame(
			"<?php\nfunction anachron_views_theme() {}\n",
			file_get_contents($this->dir . '/anachron_views.module'),
		);
		self::assertSame(
			"<?php\nfunction views_theme() {}\n",
			file_get_contents($this->dir . '/tests/views.test'),
		);
		self::assertSame(['declaration'], array_column($report['renamed'], 'kind'));
		self::assertSame([], $report['refused']);
	}

	public function testASkipNamingAFileLeavesThatFileAlone(): void
	{
		$report = CollisionIngest::apply($this->dir, ['views_theme'], ['anachron_views.module']);
		self::assertSame(
			"<?php\nfunction views_theme() {}\n",
			file_get_contents($this->dir . '/anachron_views.module'),
		);
		self::assertSame([], $report['renamed']);
	}

	public function testDeclaredListsTheModulesOwnFunctionsAndNotNestedModulesOrMethods(): void
	{
		mkdir($this->dir . '/modules/nested', 0777, true);
		file_put_contents($this->dir . '/modules/nested/views_nested.info', "name = Nested\n");
		file_put_contents(
			$this->dir . '/modules/nested/views_nested.module',
			"<?php\nfunction views_nested_menu() {}\n",
		);
		file_put_contents(
			$this->dir . '/anachron_views.install',
			"<?php\nfunction views_schema() {}\nfunction views_ui_menu() {}\nfunction image_views_data() {}\nclass views_thing {\n\tfunction views_method() {}\n}\n",
		);
		try {
			$declared = CollisionIngest::declared($this->dir, ['views', 'views_ui']);
		} finally {
			unlink($this->dir . '/modules/nested/views_nested.info');
			unlink($this->dir . '/modules/nested/views_nested.module');
			rmdir($this->dir . '/modules/nested');
			rmdir($this->dir . '/modules');
			unlink($this->dir . '/anachron_views.install');
		}
		sort($declared);

		self::assertSame(['views_schema', 'views_theme', 'views_ui_menu'], $declared);
	}

	public function testACtoolsHookNameFunctionKeepsItsDrupalSevenNameBecauseCtoolsLooksItUpByOwner(): void
	{
		file_put_contents(
			$this->dir . '/anachron_views.inc',
			"<?php\nfunction views_ctools_plugin_api_hook_name() {}\nfunction views_schema() {}\n",
		);
		try {
			$declared = CollisionIngest::declared($this->dir, ['views']);
		} finally {
			unlink($this->dir . '/anachron_views.inc');
		}

		self::assertContains('views_schema', $declared);
		self::assertNotContains('views_ctools_plugin_api_hook_name', $declared);
	}

	public function testAModuleNameComparedWithAModuleVariableBecomesTheAliasAndNothingElseDoes(): void
	{
		file_put_contents(
			$this->dir . '/anachron_views.inc',
			"<?php\nif (\$module_dir == 'views') {}\nif ('views' !== \$module) {}\n" .
				"if (\$module_dir == 'node') {}\nif (arg(2) == 'views') {}\n" .
				"if (\$handler->table != 'views') {}\nif (\$name == 'views') {}\n" .
				"if (\$module->name == 'views') {}\n",
		);
		try {
			CollisionIngest::aliasModuleLiterals($this->dir);
			$code = file_get_contents($this->dir . '/anachron_views.inc');
		} finally {
			unlink($this->dir . '/anachron_views.inc');
		}

		self::assertSame(
			"<?php\nif (\$module_dir == 'anachron_views') {}\nif ('anachron_views' !== \$module) {}\n" .
				"if (\$module_dir == 'node') {}\nif (arg(2) == 'views') {}\n" .
				"if (\$handler->table != 'views') {}\nif (\$name == 'views') {}\n" .
				"if (\$module->name == 'views') {}\n",
			$code,
		);
	}

	public function testAGetResultEntitiesLoadBecomesTheRowLoaderAndNothingElseDoes(): void
	{
		$before =
			"<?php\nclass views_plugin_query_default {\n\tpublic function get_result_entities(\$results) {\n" .
			"\t\t\$loaded = entity_load(\$type, \$ids);\n\t\treturn \$this->entity_load(\$type);\n\t}\n" .
			"\tpublic function other() {\n\t\treturn entity_load(\$type);\n\t}\n}\n";
		file_put_contents($this->dir . '/anachron_views.inc', $before);
		try {
			CollisionIngest::rowLoads($this->dir);
			$code = file_get_contents($this->dir . '/anachron_views.inc');
		} finally {
			unlink($this->dir . '/anachron_views.inc');
		}

		self::assertSame(
			str_replace(
				"\$loaded = entity_load(",
				"\$loaded = anachron_load_row_entities(",
				$before,
			),
			$code,
		);
	}

	public function testAThemeHookNamedInAThemeKeyBecomesTheAliasAndNothingElseDoes(): void
	{
		$before =
			"<?php\n\$a['#theme'] = 'views_ui_build_group_filter_form';\n" .
			"\$b = ['#theme' => 'views_view', '#type' => 'x'];\n" .
			"\$c = ['#theme' => 'node'];\n\$d = ['#theme' => 'views'];\n" .
			"\$e = ['#theme' => 'views_ui_x' . \$y];\n\$f = ['#theme' => \$hook];\n" .
			"theme('views_view', \$x);\n";
		file_put_contents($this->dir . '/anachron_views.inc', $before);
		try {
			CollisionIngest::themeHooks($this->dir);
			$code = file_get_contents($this->dir . '/anachron_views.inc');
		} finally {
			unlink($this->dir . '/anachron_views.inc');
		}

		self::assertSame(
			"<?php\n\$a['#theme'] = 'anachron_views_ui_build_group_filter_form';\n" .
				"\$b = ['#theme' => 'anachron_views_view', '#type' => 'x'];\n" .
				"\$c = ['#theme' => 'node'];\n\$d = ['#theme' => 'views'];\n" .
				"\$e = ['#theme' => 'views_ui_x' . \$y];\n\$f = ['#theme' => \$hook];\n" .
				"theme('views_view', \$x);\n",
			$code,
		);
	}

	public function testOnlyTheSearchTypeArgumentIsWrappedInAnachronSearchType(): void
	{
		$before =
			"<?php\n\$q->searchExpression(\$input, \$this->view->base_table);\n" .
			"\$s->condition(\"\$search_index.type\", \$base_table);\n" .
			"\$s->condition(\"\$other.type\", \$base_table);\n" .
			"\$or->condition(\"\$search_index.word\", \$word);\n" .
			"\$q->searchExpression(\$input);\n";
		file_put_contents($this->dir . '/anachron_views.inc', $before);
		try {
			CollisionIngest::searchTypes($this->dir);
			$code = file_get_contents($this->dir . '/anachron_views.inc');
		} finally {
			unlink($this->dir . '/anachron_views.inc');
		}

		self::assertSame(
			"<?php\n\$q->searchExpression(\$input, anachron_search_type(\$this->view->base_table));\n" .
				"\$s->condition(\"\$search_index.type\", anachron_search_type(\$base_table));\n" .
				"\$s->condition(\"\$other.type\", \$base_table);\n" .
				"\$or->condition(\"\$search_index.word\", \$word);\n" .
				"\$q->searchExpression(\$input);\n",
			$code,
		);
	}

	public function testAModuleWithNoCollidingNameIsNotChanged(): void
	{
		$before = file_get_contents($this->dir . '/anachron_views.module');
		$report = CollisionIngest::apply($this->dir, ['views_get_view']);
		self::assertSame($before, file_get_contents($this->dir . '/anachron_views.module'));
		self::assertSame([], $report['renamed']);
	}

	public function testForwardRoutesACallerOutsideTheSkippedFilesAndLeavesTheAliasAlone(): void
	{
		file_put_contents($this->dir . '/caller.module', "<?php\nviews_get_current_view();\n");
		$report = CollisionIngest::forward($this->dir, ['anachron_views.module']);
		self::assertSame(
			"<?php\nanachron_via_views_get_current_view();\n",
			file_get_contents($this->dir . '/caller.module'),
		);
		self::assertSame(
			"<?php\nfunction views_theme() {}\n",
			file_get_contents($this->dir . '/anachron_views.module'),
		);
		self::assertSame(['call'], array_column($report['renamed'], 'kind'));
		unlink($this->dir . '/caller.module');
	}

	public function testEveryForwardedNameHasAForwarderFunction(): void
	{
		foreach (CollisionIngest::FORWARDED as $name) {
			self::assertTrue(function_exists('anachron_via_' . $name), $name);
		}
	}

	#[RunInSeparateProcess]
	public function testTheForwarderCallsTheRenamedFunctionWhenItExists(): void
	{
		// eval defines each stub in its own process, where the other one is absent
		eval(
			'function anachron_template_preprocess_views_view(&$vars) { $vars["via"] = "renamed"; }'
		);
		$vars = [];
		anachron_via_template_preprocess_views_view($vars);
		self::assertSame(['via' => 'renamed'], $vars);
	}

	#[RunInSeparateProcess]
	public function testTheForwarderCallsCoresFunctionWhenNoRenamedFunctionExists(): void
	{
		eval('function template_preprocess_views_view(&$vars) { $vars["via"] = "core"; }');
		$vars = [];
		anachron_via_template_preprocess_views_view($vars);
		self::assertSame(['via' => 'core'], $vars);
	}

	#[RunInSeparateProcess]
	public function testTheViewForwardersPassViewArgumentsThrough(): void
	{
		// eval defines the stub in its own process, where no real one exists
		eval('function anachron_views_embed_view() { return func_get_args(); }');

		self::assertSame(
			['news', 'page', 7, 'tag'],
			anachron_via_views_embed_view('news', 'page', 7, 'tag'),
		);
		self::assertSame(['news'], anachron_via_views_embed_view('news'));
	}
}

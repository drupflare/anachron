<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupal\Component\Serialization\Yaml;
use Drupflare\Anachron\Drupal\Extension\LegacyInfoConverter;
use Drupflare\Anachron\Drupal\Extension\ModuleAliases;
use PHPUnit\Framework\TestCase;

final class LegacyInfoConverterTest extends TestCase
{
	public function testAProfileFileMakesAProfileAndAModuleFileMakesAModule(): void
	{
		self::assertSame('profile', LegacyInfoConverter::kind([], ['info', 'profile', 'install']));
		self::assertSame('module', LegacyInfoConverter::kind([], ['info', 'module']));
	}

	public function testRegionsOrAStylesheetMakeATheme(): void
	{
		self::assertSame('theme', LegacyInfoConverter::kind(['regions' => ['a' => 'A']], ['info']));
		self::assertSame('theme', LegacyInfoConverter::kind(['stylesheets' => []], ['info']));
		self::assertSame('module', LegacyInfoConverter::kind([], ['info']));
	}

	public function testDependenciesLoseVersionConstraintsAndProjectPrefixes(): void
	{
		$result = LegacyInfoConverter::convert(
			['name' => 'x', 'dependencies' => ['views (>=3.0)', 'drupal:block', 'ctools']],
			'module',
		);
		self::assertSame(['views', 'block', 'ctools'], $result['info']['dependencies']);
	}

	public function testADependencyOnAnAliasedModuleMapsToItsAliasWhenTheAliasesAreGiven(): void
	{
		$info = ['name' => 'x', 'dependencies' => ['views', 'list', 'media']];
		self::assertSame(
			['views', 'options', 'media'],
			LegacyInfoConverter::convert($info, 'module')['info']['dependencies'],
		);
		$converted = LegacyInfoConverter::convert($info, 'module', ModuleAliases::TABLE)['info'];
		self::assertSame(
			['anachron_views', 'options', 'anachron_media'],
			$converted['dependencies'],
		);
	}

	public function testRenamedCoreModulesAreMappedAndRemovedOnesAreDroppedAndReported(): void
	{
		$result = LegacyInfoConverter::convert(
			[
				'name' => 'x',
				'dependencies' => ['list', 'menu', 'number', 'field_sql_storage', 'list'],
			],
			'module',
		);
		self::assertSame(['options', 'menu_ui'], $result['info']['dependencies']);
		self::assertSame(
			['dependencies: number', 'dependencies: field_sql_storage'],
			$result['dropped'],
		);
	}

	public function testTheDeclaredCoreIsNotCopiedAndStylesheetsAreReportedAsDropped(): void
	{
		$result = LegacyInfoConverter::convert(
			['name' => 'x', 'core' => '7.x', 'stylesheets' => ['all' => ['a.css']]],
			'theme',
		);
		self::assertArrayNotHasKey('core', $result['info']);
		self::assertArrayNotHasKey('stylesheets', $result['info']);
		self::assertSame(['stylesheets'], $result['dropped']);
		self::assertSame('theme', $result['info']['type']);
	}

	public function testTheYamlRoundTripsThroughCoresParser(): void
	{
		$info = [
			'type' => 'module',
			'name' => "It's a name",
			'hidden' => true,
			'dependencies' => ['block', 'options'],
			'regions' => ['content' => 'Content', 'header' => 'Header'],
		];
		self::assertSame($info, Yaml::decode(LegacyInfoConverter::toYaml($info)));
	}

	public function testTheFilesListSurvivesBecauseTheInfoFileIsNotDelivered(): void
	{
		$result = LegacyInfoConverter::convert(
			['name' => 'M', 'files' => ['includes/a.inc', 'm.test']],
			'module',
		);

		self::assertSame(['includes/a.inc', 'm.test'], $result['info']['files']);
	}

	public function testKeysAModuleReadsBackSurviveAndCoreOnlyKeysDoNot(): void
	{
		$features = ['ctools' => ['panels_mini:panels_mini:1'], 'user_role' => ['editor']];
		$result = LegacyInfoConverter::convert(
			[
				'name' => 'M',
				'core' => '7.x',
				'php' => '5.2.4',
				'features' => $features,
				'ctools' => ['panels_mini:1'],
				'type' => 'theme',
				'libraries' => ['x'],
				'empty' => [],
			],
			'module',
		);

		self::assertSame($features, $result['info']['features']);
		self::assertSame('5.2.4', $result['info']['php']);
		self::assertSame(['panels_mini:1'], $result['info']['ctools']);
		self::assertSame('module', $result['info']['type']);
		self::assertArrayNotHasKey('core', $result['info']);
		self::assertArrayNotHasKey('libraries', $result['info']);
		self::assertArrayNotHasKey('empty', $result['info']);
		self::assertSame(
			$result['info'],
			Yaml::decode(LegacyInfoConverter::toYaml($result['info'])),
		);
	}

	public function testAnEntryFileOfAMovedModuleFollowsItsAliasAndOtherFilesDoNot(): void
	{
		$result = LegacyInfoConverter::convert(
			[
				'name' => 'Views UI',
				'files' => ['views_ui.module', 'views.module', 'a/views_ui.inc'],
			],
			'module',
			['views_ui' => 'anachron_views_ui'],
			'views_ui',
		);

		self::assertSame(
			['anachron_views_ui.module', 'views.module', 'a/views_ui.inc'],
			$result['info']['files'],
		);
	}

	public function testANameWithoutOneGetsAPlaceholderSoCoreCanReadTheFile(): void
	{
		$result = LegacyInfoConverter::convert([], 'module');
		self::assertSame('Converted extension', $result['info']['name']);
	}

	public function testTheScriptConvertsATreeAndKeepsTheInfoFilesAndTheSource(): void
	{
		$base = sys_get_temp_dir() . '/anachron-convert-' . bin2hex(random_bytes(4));
		mkdir("$base/in/m", 0777, true);
		mkdir("$base/in/t", 0777, true);
		file_put_contents(
			"$base/in/m/m.info",
			"name = M\ncore = 7.x\ndependencies[] = list\nfiles[] = m.inc\n",
		);
		file_put_contents("$base/in/m/m.module", "<?php\n");
		file_put_contents("$base/in/t/t.info", "name = T\nregions[content] = Content\n");
		file_put_contents("$base/in/t/template.php", "<?php\n");
		file_put_contents("$base/in/t/done.info", "name = D\n");
		file_put_contents("$base/in/t/done.info.yml", "name: D\ntype: theme\n");

		$bin = dirname(__DIR__, 4) . '/bin/convert-info.php';
		exec(
			escapeshellarg(PHP_BINARY) .
				' ' .
				escapeshellarg($bin) .
				' ' .
				escapeshellarg("$base/in") .
				' ' .
				escapeshellarg("$base/out"),
			$output,
			$status,
		);
		$report = json_decode(implode("\n", $output), true);

		self::assertSame(0, $status);
		self::assertSame(['m', 't'], array_column($report['converted'], 'name'));
		self::assertSame(['module', 'theme'], array_column($report['converted'], 'type'));
		self::assertFileExists("$base/out/m/m.info");
		self::assertSame(
			[
				'type' => 'module',
				'name' => 'M',
				'files' => ['m.inc'],
				'dependencies' => ['options'],
			],
			Yaml::decode((string) file_get_contents("$base/out/m/m.info.yml")),
		);
		self::assertFileExists("$base/out/t/t.theme");
		self::assertSame("name: D\ntype: theme\n", file_get_contents("$base/out/t/done.info.yml"));
		self::assertSame(
			"name = M\ncore = 7.x\ndependencies[] = list\nfiles[] = m.inc\n",
			file_get_contents("$base/in/m/m.info"),
		);
		self::assertFileDoesNotExist("$base/in/m/m.info.yml");
	}

	public function testTheRenameFlagMovesAnAliasedModuleAndRenamesItsCollidingFunctions(): void
	{
		$base = sys_get_temp_dir() . '/anachron-convert-alias-' . bin2hex(random_bytes(4));
		mkdir("$base/in/views", 0777, true);
		file_put_contents(
			"$base/in/views/views.info",
			"name = Views\ncore = 7.x\nfiles[] = views.inc\n",
		);
		file_put_contents(
			"$base/in/views/views.module",
			"<?php\nfunction views_theme() {}\nviews_theme();\n",
		);
		file_put_contents("$base/in/views/views.inc", "<?php\n");
		file_put_contents(
			"$base/collisions.tsv",
			"kind\tname\tlocation\nfunction\tviews_theme\tviews.module:2\n",
		);

		$bin = dirname(__DIR__, 4) . '/bin/convert-info.php';
		exec(
			escapeshellarg(PHP_BINARY) .
				' ' .
				escapeshellarg($bin) .
				' ' .
				escapeshellarg("$base/in") .
				' ' .
				escapeshellarg("$base/out") .
				' --rename-core-collisions --collisions=' .
				escapeshellarg("views=$base/collisions.tsv"),
			$output,
			$status,
		);
		$report = json_decode(implode("\n", $output), true);

		self::assertSame(0, $status);
		self::assertSame('anachron_views', $report['coreCollisions'][0]['module']);
		self::assertSame([], $report['coreCollisionSkipped']);
		self::assertFileDoesNotExist("$base/out/views");
		self::assertSame(
			"<?php\nfunction anachron_views_theme() {}\nanachron_views_theme();\n",
			file_get_contents("$base/out/anachron_views/anachron_views.module"),
		);
		self::assertFileExists("$base/out/anachron_views/anachron_views.info");
		self::assertFileExists("$base/out/anachron_views/views.inc");
		self::assertFileExists("$base/out/anachron_views/anachron_views.info.yml");
	}

	public function testTwoAliasedModulesInOneDirectoryMoveTogetherWithTheirCollisions(): void
	{
		$base = sys_get_temp_dir() . '/anachron-convert-shared-' . bin2hex(random_bytes(4));
		mkdir("$base/in/views/includes", 0777, true);
		mkdir("$base/in/other", 0777, true);
		file_put_contents(
			"$base/in/views/views.info",
			"name = Views\ncore = 7.x\ndependencies[] = ctools\n",
		);
		file_put_contents(
			"$base/in/views/views_ui.info",
			"name = Views UI\ncore = 7.x\ndependencies[] = views\nfiles[] = views_ui.module\n",
		);
		file_put_contents(
			"$base/in/views/views.module",
			"<?php\nfunction views_theme() {}\nviews_theme();\n",
		);
		file_put_contents("$base/in/views/views_ui.module", "<?php\nfunction views_ui_form() {}\n");
		file_put_contents(
			"$base/in/views/includes/admin.inc",
			"<?php\nfunction views_ui_nojs_submit() {\n\tviews_theme();\n}\n",
		);
		file_put_contents(
			"$base/in/other/other.info",
			"name = Other\ncore = 7.x\ndependencies[] = link\n",
		);
		file_put_contents("$base/in/link.info", "name = Link\ncore = 7.x\n");
		file_put_contents(
			"$base/views.tsv",
			"kind\tname\tlocation\n" .
				"function\tviews_theme\tviews.module:2\n" .
				"function\tviews_ui_nojs_submit\tincludes/admin.inc:2\n",
		);
		file_put_contents(
			"$base/views_ui.tsv",
			"kind\tname\tlocation\nfunction\tviews_ui_form\tviews_ui.module:2\n",
		);

		$bin = dirname(__DIR__, 4) . '/bin/convert-info.php';
		exec(
			escapeshellarg(PHP_BINARY) .
				' ' .
				escapeshellarg($bin) .
				' ' .
				escapeshellarg("$base/in") .
				' ' .
				escapeshellarg("$base/out") .
				' --rename-core-collisions --collisions=' .
				escapeshellarg("views=$base/views.tsv") .
				' --collisions=' .
				escapeshellarg("views_ui=$base/views_ui.tsv"),
			$output,
			$status,
		);
		$report = json_decode(implode("\n", $output), true);

		self::assertSame(0, $status);
		self::assertSame(['anachron_views'], array_column($report['coreCollisions'], 'module'));
		self::assertSame(['anachron_views'], array_column($report['coreCollisions'], 'path'));
		self::assertSame(['views', 'views_ui'], array_column($report['movedModules'], 'from'));
		self::assertSame(
			['anachron_views', 'anachron_views_ui'],
			array_column($report['movedModules'], 'module'),
		);
		self::assertSame(
			[
				[
					'path' => 'views',
					'modules' => ['views', 'views_ui'],
					'alias' => 'anachron_views',
					'aliasFrom' => 'directory name',
				],
			],
			$report['sharedDirectory'],
		);
		self::assertSame(
			['module at the source root'],
			array_column($report['coreCollisionSkipped'], 'reason'),
		);
		self::assertFileDoesNotExist("$base/out/views");
		self::assertSame(
			"<?php\nfunction anachron_views_theme() {}\nanachron_views_theme();\n",
			file_get_contents("$base/out/anachron_views/anachron_views.module"),
		);
		self::assertSame(
			"<?php\nfunction anachron_views_ui_form() {}\n",
			file_get_contents("$base/out/anachron_views/anachron_views_ui.module"),
		);
		self::assertSame(
			"<?php\nfunction anachron_views_ui_nojs_submit() {\n\tanachron_views_theme();\n}\n",
			file_get_contents("$base/out/anachron_views/includes/admin.inc"),
		);
		self::assertFileExists("$base/out/anachron_views/anachron_views.info");
		self::assertFileExists("$base/out/anachron_views/anachron_views_ui.info");
		self::assertFileDoesNotExist("$base/out/anachron_views/views.module");
		self::assertSame(
			[
				'type' => 'module',
				'name' => 'Views',
				'dependencies' => ['ctools'],
			],
			Yaml::decode(
				(string) file_get_contents("$base/out/anachron_views/anachron_views.info.yml"),
			),
		);
		self::assertSame(
			[
				'type' => 'module',
				'name' => 'Views UI',
				'files' => ['anachron_views_ui.module'],
				'dependencies' => ['anachron_views'],
			],
			Yaml::decode(
				(string) file_get_contents("$base/out/anachron_views/anachron_views_ui.info.yml"),
			),
		);
		$other = Yaml::decode((string) file_get_contents("$base/out/other/other.info.yml"));
		self::assertSame(['link'], $other['dependencies']);
	}
}

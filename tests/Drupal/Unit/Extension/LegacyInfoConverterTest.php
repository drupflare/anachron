<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupal\Component\Serialization\Yaml;
use Drupflare\Anachron\Drupal\Extension\LegacyInfoConverter;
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
}

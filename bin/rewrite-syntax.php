<?php

/**
 * @file
 * Copies a module directory and rewrites the syntax PHP removed that the rewriter can fix.
 *
 * Usage: php rewrite-syntax.php <source directory> <output directory> [--php-only] [--joomla]
 *
 * With --php-only, for code that is not Drupal, only the PHP rewrites run: nothing about Drupal
 * constants, includes, services or database calls. With --joomla, the same PHP rewrites run, then
 * `CallRewriter` sends the database methods Joomla 6 removed, such as `query()` and
 * `getErrorMsg()`, to `Joomla\Calls`. `JoomlaVersion` sets the installer's maximum version to 99,
 * and reads `JVERSION` as 3.10.12 in a package whose manifest is written for Joomla 3. A MySQL
 * install script gets an explicit default on each column Joomla 3 filled in without one.
 *
 * That is the curly string offset, `$s{0}` and `$s {0}`, and the REQUEST_TIME constant, which
 * becomes a call that reads the current request time, the NODE_NEW_LIMIT constant becomes
 * `\anachron_node_new_limit()` (the request time less thirty days), and the `array` type of a
 * `$form_state`
 * parameter, which Drupal 11 passes as an object that reads like an array. A use of the constant PHP
 * evaluates at compile time (a parameter default, a constant declaration, a property default)
 * stays as written and is listed under `refused`. The source is only read. The output directory
 * must not exist or must be empty. A JSON report goes to standard output: the files seen and
 * changed, and the refused uses. Every file also goes through `DeprecationRewriter`, which
 * rewrites the forms PHP 8.0 to 8.5 deprecate and lists the ones it refuses under `refused`.
 * The Drupal rewriters run after that: `LegacyIncludeRewriter` drops a require of a Drupal 7 core
 * include file, whose functions anachron already defines, `LegacyDispatchRewriter` puts the event
 * first in a `dispatch(name, event)` call, `LegacyDbSelectRewriter` turns a Drupal 7
 * `Database::getConnection()->select()` into `db_select()` so the legacy entity tables are served,
 * `LegacyAddIndexRewriter` gives a three-argument `addIndex()` the `$spec` Drupal 11 requires,
 * `LegacyImportRewriter` points an import of a removed
 * Drupal 8 to 10 class at its replacement, and `LegacyServiceRewriter` renames a service argument
 * that core re-typed. A by-reference `$form_state` parameter of a class method loses its `&` as
 * well, because Drupal 11 takes the form state by value. `ParameterTypeRewriter` runs last over
 * the whole tree and drops the type of a parameter that a parent in the tree leaves untyped, and
 * `LegacyConfigExportRewriter` gives a configuration entity annotation its `config_export` key from
 * the module's config schema. `LegacyDisplayRewriter` writes a hidden base field display option as
 * a hidden region. YAML files go through
 * `LegacyYamlRewriter`, which keeps the last of a repeated key as the old parser did, and
 * `LegacyServiceRewriter` for `*.services.yml`.
 */

declare(strict_types=1);

use Drupflare\Anachron\Drupal\Extension\ExtensionEra;
use Drupflare\Anachron\Drupal\Extension\LegacyConfigExportRewriter;
use Drupflare\Anachron\Drupal\Extension\LegacyAddIndexRewriter;
use Drupflare\Anachron\Drupal\Extension\LegacyDbSelectRewriter;
use Drupflare\Anachron\Drupal\Extension\LegacyDispatchRewriter;
use Drupflare\Anachron\Drupal\Extension\LegacyDisplayRewriter;
use Drupflare\Anachron\Drupal\Extension\LegacyImportRewriter;
use Drupflare\Anachron\Drupal\Extension\LegacyIncludeRewriter;
use Drupflare\Anachron\Drupal\Extension\LegacyServiceRewriter;
use Drupflare\Anachron\Drupal\Extension\LegacyYamlRewriter;
use Drupflare\Anachron\Joomla\Rewrite\CallRewriter;
use Drupflare\Anachron\Joomla\Rewrite\InstallSqlRewriter;
use Drupflare\Anachron\Joomla\Rewrite\Joomla3Manifest;
use Drupflare\Anachron\Joomla\Rewrite\JoomlaVersion;
use Drupflare\Anachron\Php\DeprecationRewriter;
use Drupflare\Anachron\Php\ParameterTypeRewriter;
use Drupflare\Anachron\Php\SyntaxRewriter;

require_once dirname(__DIR__) . '/src/Drupal/Extension/ExtensionEra.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/LegacyConfigExportRewriter.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/LegacyAddIndexRewriter.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/LegacyDbSelectRewriter.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/LegacyDispatchRewriter.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/LegacyDisplayRewriter.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/LegacyImportRewriter.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/LegacyIncludeRewriter.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/LegacyServiceRewriter.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/LegacyYamlRewriter.php';
require_once dirname(__DIR__) . '/src/Joomla/Rewrite/CallRewriter.php';
require_once dirname(__DIR__) . '/src/Joomla/Rewrite/InstallSqlRewriter.php';
require_once dirname(__DIR__) . '/src/Joomla/Rewrite/Joomla3Manifest.php';
require_once dirname(__DIR__) . '/src/Joomla/Rewrite/JoomlaVersion.php';
require_once dirname(__DIR__) . '/src/Php/DeprecationRewriter.php';
require_once dirname(__DIR__) . '/src/Php/ParameterTypeRewriter.php';
require_once dirname(__DIR__) . '/src/Php/SyntaxRewriter.php';

$extensions = ['php', 'module', 'inc', 'install', 'theme', 'engine', 'profile'];
$joomla = in_array('--joomla', $argv, true);
$phpOnly = in_array('--php-only', $argv, true) || $joomla;
$argv = array_values(array_diff($argv, ['--php-only', '--joomla']));
$from = isset($argv[1]) ? realpath($argv[1]) : false;
$to = $argv[2] ?? null;
if ($from === false || !is_dir($from) || $to === null) {
	fwrite(
		STDERR,
		'usage: php rewrite-syntax.php <source directory> <output directory> [--php-only]' .
			" [--joomla]\n",
	);
	exit(2);
}
if (is_dir($to) && (scandir($to) ?: []) !== ['.', '..']) {
	fwrite(STDERR, "the output directory is not empty: $to\n");
	exit(2);
}
if (realpath($to) === $from) {
	fwrite(STDERR, "the output directory is the source directory\n");
	exit(2);
}

$files = [];
$walk = new RecursiveIteratorIterator(
	new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
		static fn(SplFileInfo $file): bool => $file->getFilename() !== '.git',
	),
);
foreach ($walk as $file) {
	if ($file->isFile() && !$file->isLink()) {
		$files[] = substr($file->getPathname(), strlen($from) + 1);
	}
}
sort($files);

// the drupal 7 entity module declares entity_delete_multiple itself, so only drupal 8 alpha code
// means core's
$era = new ExtensionEra(
	$files,
	static fn(string $f): string => (string) file_get_contents($from . '/' . $f),
);
$rewriters = [];
// drupal 7 code ran on php 5 and 7, so its comparisons keep their answer
foreach (
	[
		[[...SyntaxRewriter::D7_ARRAY_CALLS, 'field_info_instance', 'field_info_instances'], true],
		[['entity_delete_multiple'], false],
	]
	as [$legacyCalls, $numericComparisons]
) {
	$rewriters[] = new SyntaxRewriter(
		'\anachron_request_time()',
		['form_state'],
		new DeprecationRewriter(),
		$legacyCalls,
		$numericComparisons,
	);
}
[$drupalSevenRewriter, $laterRewriter] = $rewriters;
$plainRewriter = new SyntaxRewriter(
	deprecations: new DeprecationRewriter(),
	legacyCalls: SyntaxRewriter::D7_ARRAY_CALLS,
	numericComparisons: true,
);
$dispatches = new LegacyDispatchRewriter();
$dbSelects = new LegacyDbSelectRewriter();
$addIndexes = new LegacyAddIndexRewriter();
$includes = new LegacyIncludeRewriter();
$services = new LegacyServiceRewriter();
$yaml = new LegacyYamlRewriter();
$imports = new LegacyImportRewriter();
$parameters = new ParameterTypeRewriter();
$configExport = new LegacyConfigExportRewriter();
$displays = new LegacyDisplayRewriter();
$calls = new CallRewriter();
$installSql = new InstallSqlRewriter();
$version = new JoomlaVersion();
$manifests = [];
$installers = [];
if ($joomla) {
	foreach ($files as $relative) {
		if (pathinfo($relative, PATHINFO_EXTENSION) !== 'xml') {
			continue;
		}
		$xml = (string) file_get_contents($from . '/' . $relative);
		if (Joomla3Manifest::isManifest($xml)) {
			$key = dirname($relative) === '.' ? '' : dirname($relative);
			$manifests[$key] = Joomla3Manifest::isJoomla3($xml);
			if (preg_match_all('#<scriptfile>\s*([^<\s]+)\s*</scriptfile>#', $xml, $scripts)) {
				foreach ($scripts[1] as $script) {
					$installers[($key === '' ? '' : $key . '/') . $script] = true;
				}
			}
		}
	}
}
// a package that names joomla 4 classes runs there too, whatever its manifest version says
foreach ($manifests === [] ? [] : $files as $relative) {
	if (
		pathinfo($relative, PATHINFO_EXTENSION) === 'php' &&
		!str_contains('/' . $relative, '/vendor/') &&
		Joomla3Manifest::namesJoomla4((string) file_get_contents($from . '/' . $relative))
	) {
		$key = Joomla3Manifest::governor($manifests, $relative);
		if ($key !== null) {
			$manifests[$key] = false;
		}
	}
}
$pending = [];
$untouched = [];
$changed = [];
$refused = [];
$php = 0;
foreach ($files as $relative) {
	$target = $to . '/' . $relative;
	if (!is_dir(dirname($target))) {
		mkdir(dirname($target), 0777, true);
	}
	if (!$phpOnly && in_array(pathinfo($relative, PATHINFO_EXTENSION), ['yml', 'yaml'], true)) {
		$source = (string) file_get_contents($from . '/' . $relative);
		$fileRefused = [];
		$passthrough = $era->passthrough($relative);
		$text = $passthrough ? $source : $yaml->rewrite($source, $fileRefused);
		if (!$passthrough && str_ends_with($relative, '.services.yml')) {
			$text = $services->rewriteYaml($text, $fileRefused);
		}
		if ($text !== $source) {
			$changed[] = $relative;
		}
		foreach ($fileRefused as $use) {
			$refused[] = ['file' => $relative] + $use;
		}
		file_put_contents($target, $text);
		continue;
	}
	// joomla 3 ran without strict mode, so its mysql install scripts name the defaults it filled in
	if (
		$joomla &&
		pathinfo($relative, PATHINFO_EXTENSION) === 'sql' &&
		!preg_match('/postgres|sqlsrv|sqlazure/i', $relative)
	) {
		$source = (string) file_get_contents($from . '/' . $relative);
		$report = $installSql->rewrite($source);
		file_put_contents($target, $report['sql']);
		if ($report['sql'] !== $source) {
			$changed[] = $relative;
		}
		foreach ($report['unparsed'] as $statement) {
			$refused[] = ['file' => $relative, 'reason' => $statement['reason']];
		}
		continue;
	}
	if (!in_array(pathinfo($relative, PATHINFO_EXTENSION), $extensions, true)) {
		copy($from . '/' . $relative, $target);
		continue;
	}
	$php++;
	$source = (string) file_get_contents($from . '/' . $relative);
	if ($phpOnly) {
		$fileRefused = [];
		$code = $plainRewriter->rewrite($source, $fileRefused);
		if ($joomla) {
			$code = $calls->rewrite($code);
			$code = $version->rewrite(
				$code,
				Joomla3Manifest::governs($manifests, $relative),
				isset($installers[$relative]),
			);
		}
		file_put_contents($target, $code);
		$pending[] = $relative;
		foreach ($fileRefused as $use) {
			$refused[] = ['file' => $relative] + $use;
		}
		continue;
	}
	if ($era->passthrough($relative)) {
		$untouched[$relative] = true;
		file_put_contents($target, $source);
		$pending[] = $relative;
		continue;
	}
	$fileRefused = [];
	$drupal7 = $era->drupalSeven($relative);
	$code = ($drupal7 ? $drupalSevenRewriter : $laterRewriter)->rewrite($source, $fileRefused);
	$code = $includes->rewrite($code, $fileRefused);
	$code = $dispatches->rewrite($code, $fileRefused);
	$code = $drupal7 ? $dbSelects->rewrite($code) : $code;
	$code = $drupal7 ? $addIndexes->rewrite($code) : $code;
	$code = $services->rewritePhp($code, $fileRefused);
	$code = $imports->rewrite($code, $fileRefused);
	$code = $displays->rewrite($code);
	foreach ($fileRefused as $use) {
		$refused[] = ['file' => $relative] + $use;
	}
	file_put_contents($target, $code);
	$pending[] = $relative;
}

// each result waits on disk, so memory follows the largest file and not the whole tree
$tree = [];
foreach ($pending as $relative) {
	$tree += $parameters->index((string) file_get_contents($to . '/' . $relative));
}
$schemas = [];
foreach ($files as $relative) {
	if (preg_match('#^(.*/)?config/schema/[^/]+\.yml$#', $relative, $match)) {
		$schemas[$match[1]] =
			($schemas[$match[1]] ?? '') . file_get_contents($from . '/' . $relative) . "\n";
	}
}
foreach ($pending as $relative) {
	if (isset($untouched[$relative])) {
		continue;
	}
	$code = $parameters->rewrite((string) file_get_contents($to . '/' . $relative), $tree);
	if (
		str_contains($code, '@ConfigEntityType(') &&
		preg_match('/^namespace Drupal\\\\([a-z0-9_]+)\\\\/m', $code, $module)
	) {
		foreach ($files as $info) {
			if (basename($info) === $module[1] . '.info.yml') {
				$code = $configExport->rewrite(
					$code,
					$schemas[dirname($info) === '.' ? '' : dirname($info) . '/'] ?? '',
				);
				break;
			}
		}
	}
	if ($code !== file_get_contents($from . '/' . $relative)) {
		$changed[] = $relative;
	}
	file_put_contents($to . '/' . $relative, $code);
}
sort($changed);

echo json_encode(
	['files' => count($files), 'php' => $php, 'changed' => $changed, 'refused' => $refused],
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
),
	"\n";

<?php

/**
 * @file
 * Copies a module directory and rewrites the syntax PHP removed that the rewriter can fix.
 *
 * Usage: php rewrite-syntax.php <source directory> <output directory>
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
require_once dirname(__DIR__) . '/src/Php/DeprecationRewriter.php';
require_once dirname(__DIR__) . '/src/Php/ParameterTypeRewriter.php';
require_once dirname(__DIR__) . '/src/Php/SyntaxRewriter.php';

$extensions = ['php', 'module', 'inc', 'install', 'theme', 'engine', 'profile'];
$from = isset($argv[1]) ? realpath($argv[1]) : false;
$to = $argv[2] ?? null;
if ($from === false || !is_dir($from) || $to === null) {
	fwrite(STDERR, "usage: php rewrite-syntax.php <source directory> <output directory>\n");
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
foreach (
	[
		[...SyntaxRewriter::D7_ARRAY_CALLS, 'field_info_instance', 'field_info_instances'],
		['entity_delete_multiple'],
	]
	as $legacyCalls
) {
	$rewriters[] = new SyntaxRewriter(
		'\anachron_request_time()',
		['form_state'],
		new DeprecationRewriter(),
		$legacyCalls,
	);
}
[$drupalSevenRewriter, $laterRewriter] = $rewriters;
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
$pending = [];
$sources = [];
$untouched = [];
$changed = [];
$refused = [];
$php = 0;
foreach ($files as $relative) {
	$target = $to . '/' . $relative;
	if (!is_dir(dirname($target))) {
		mkdir(dirname($target), 0777, true);
	}
	if (in_array(pathinfo($relative, PATHINFO_EXTENSION), ['yml', 'yaml'], true)) {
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
	if (!in_array(pathinfo($relative, PATHINFO_EXTENSION), $extensions, true)) {
		copy($from . '/' . $relative, $target);
		continue;
	}
	$php++;
	$source = (string) file_get_contents($from . '/' . $relative);
	$sources[$relative] = $source;
	if ($era->passthrough($relative)) {
		$untouched[$relative] = true;
		$pending[$relative] = $source;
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
	$pending[$relative] = $code;
}

$tree = [];
foreach ($pending as $code) {
	$tree += $parameters->index($code);
}
$schemas = [];
foreach ($files as $relative) {
	if (preg_match('#^(.*/)?config/schema/[^/]+\.yml$#', $relative, $match)) {
		$schemas[$match[1]] =
			($schemas[$match[1]] ?? '') . file_get_contents($from . '/' . $relative) . "\n";
	}
}
foreach ($pending as $relative => $code) {
	if (isset($untouched[$relative])) {
		file_put_contents($to . '/' . $relative, $code);
		continue;
	}
	$code = $parameters->rewrite($code, $tree);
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
	if ($code !== $sources[$relative]) {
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

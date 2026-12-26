<?php

/**
 * @file
 * Copies a Drupal 7 tree and writes an `.info.yml` beside every `.info` file that has none.
 *
 * Usage: php convert-info.php <source directory> <output directory>
 *     [--rename-core-collisions --collisions=<module>=<collisions.tsv> ...]
 *
 * The source is only read. The output directory must not exist or must be empty. The `.info` files
 * stay, because the layer reads their `files[]` lists. A JSON report goes to standard output: the
 * extensions converted with their type and dependencies, and what each conversion dropped.
 *
 * With the rename flag, a module whose machine name is also a Drupal 11 core module (the names in
 * ModuleAliases::TABLE) is copied to a directory and file set under its alias, and the functions
 * that collide with core, listed as `function` rows of that module's collisions file, are renamed in
 * every runtime file of the output. Aliased modules that share a directory move together to one
 * alias directory, named after the module the directory is named after, and their collisions are
 * renamed there together. The source root is never moved.
 */

declare(strict_types=1);

use Drupflare\Anachron\Drupal\Extension\CollisionIngest;
use Drupflare\Anachron\Drupal\Extension\ExtensionEra;
use Drupflare\Anachron\Drupal\Extension\HookInfoRewriter;
use Drupflare\Anachron\Drupal\Extension\LegacyInfoConverter;
use Drupflare\Anachron\Drupal\Extension\ModuleAliases;

require_once dirname(__DIR__) . '/src/Drupal/Extension/HookInfoRewriter.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/LegacyInfoConverter.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/ModuleAliases.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/CollisionIngest.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/ExtensionEra.php';
require_once dirname(__DIR__) . '/src/Php/CollisionRenamer.php';
require_once dirname(__DIR__) . '/src/Drupal/functions/common.php';

$options = array_values(
	array_filter(
		array_slice($argv, 1),
		static fn(string $arg): bool => str_starts_with($arg, '--'),
	),
);
$args = array_values(array_diff(array_slice($argv, 1), $options));
$from = isset($args[0]) ? realpath($args[0]) : false;
$to = $args[1] ?? null;
$renameCollisions = in_array('--rename-core-collisions', $options, true);
$collisionFiles = [];
foreach ($options as $option) {
	if (preg_match('/^--collisions=([a-z_]+)=(.+)$/', $option, $match)) {
		$collisionFiles[$match[1]] = $match[2];
	}
}
$usage =
	'usage: php convert-info.php <source directory> <output directory> ' .
	"[--rename-core-collisions --collisions=<module>=<collisions.tsv> ...]\n";
if ($from === false || !is_dir($from) || $to === null) {
	fwrite(STDERR, $usage);
	exit(2);
}
if ($renameCollisions && $collisionFiles === []) {
	fwrite(STDERR, $usage);
	exit(2);
}
foreach ($collisionFiles as $file) {
	if (!is_file($file)) {
		fwrite(STDERR, "no collisions file: $file\n");
		exit(2);
	}
}
$aliases = $renameCollisions ? ModuleAliases::TABLE : [];
if (is_dir($to) && (scandir($to) ?: []) !== ['.', '..']) {
	fwrite(STDERR, "the output directory is not empty: $to\n");
	exit(2);
}

$walk = new RecursiveIteratorIterator(
	new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
		static fn(SplFileInfo $file): bool => $file->getFilename() !== '.git',
	),
);
$files = [];
foreach ($walk as $file) {
	if ($file->isFile() && !$file->isLink()) {
		$files[] = substr($file->getPathname(), strlen($from) + 1);
	}
}
sort($files);
$era = new ExtensionEra(
	$files,
	static fn(string $f): string => (string) file_get_contents($from . '/' . $f),
);

$byDir = [];
foreach ($files as $relative) {
	$byDir[dirname($relative)][] = basename($relative);
}

$moduleDirs = [];
foreach ($files as $relative) {
	if (str_ends_with($relative, '.info') && isset($aliases[basename($relative, '.info')])) {
		$moduleDirs[dirname($relative)][] = basename($relative, '.info');
	}
}
$movedTo = [];
$moved = [];
$movedModules = [];
$aliasDirs = [];
$sharedDirectory = [];
$collisionSkipped = [];
foreach ($moduleDirs as $dir => $legacyNames) {
	if ($dir === '.') {
		$collisionSkipped[] = [
			'path' => $dir,
			'modules' => $legacyNames,
			'reason' => 'module at the source root',
		];
		continue;
	}
	$named = in_array(basename($dir), $legacyNames, true) ? basename($dir) : $legacyNames[0];
	$alias = $aliases[$named];
	$newDir = dirname($dir) === '.' ? $alias : dirname($dir) . '/' . $alias;
	$aliasDirs[$newDir] = ['legacy' => $named, 'alias' => $alias, 'modules' => $legacyNames];
	if (count($legacyNames) > 1) {
		$sharedDirectory[] = [
			'path' => $dir,
			'modules' => $legacyNames,
			'alias' => $alias,
			'aliasFrom' => $named === basename($dir) ? 'directory name' : 'first module',
		];
	}
	foreach ($legacyNames as $legacy) {
		$moved[$legacy] = $aliases[$legacy];
		$movedModules[] = ['from' => $legacy, 'module' => $aliases[$legacy], 'path' => $newDir];
	}
	foreach ($files as $relative) {
		if (!str_starts_with($relative, "$dir/")) {
			continue;
		}
		$rest = substr($relative, strlen($dir) + 1);
		$entry = in_array(
			pathinfo($rest, PATHINFO_EXTENSION),
			['info', 'module', 'install', 'theme', 'profile'],
			true,
		);
		if (!str_contains($rest, '/') && $entry) {
			foreach ($legacyNames as $legacy) {
				if (str_starts_with($rest, "$legacy.")) {
					$rest = $aliases[$legacy] . substr($rest, strlen($legacy));
					break;
				}
			}
		}
		$movedTo[$relative] = "$newDir/$rest";
	}
}

$names = [];
foreach ($aliasDirs as $alias) {
	foreach ($alias['modules'] as $legacy) {
		$tsv = $collisionFiles[$legacy] ?? null;
		if ($tsv === null) {
			continue;
		}
		foreach (array_slice(file($tsv, FILE_IGNORE_NEW_LINES) ?: [], 1) as $line) {
			[$kind, $name] = array_pad(explode("\t", $line), 2, '');
			if ($kind === 'function' && $name !== '') {
				$names[] = $name;
			}
		}
	}
}
$names = array_values(array_unique($names));

$converted = [];
$hookInfo = new HookInfoRewriter();
$hookInfoWrapped = [];
$phpExtensions = ['module', 'inc', 'install', 'profile', 'theme'];
foreach ($files as $relative) {
	$target = $to . '/' . ($movedTo[$relative] ?? $relative);
	if (!is_dir(dirname($target))) {
		mkdir(dirname($target), 0777, true);
	}
	copy($from . '/' . $relative, $target);
	if (
		in_array(pathinfo($relative, PATHINFO_EXTENSION), $phpExtensions, true) &&
		!$era->passthrough($relative)
	) {
		$source = (string) file_get_contents($from . '/' . $relative);
		$wrapped = $hookInfo->rewrite($source);
		if ($wrapped !== $source) {
			file_put_contents($target, $wrapped);
			$hookInfoWrapped[] = $relative;
		}
	}
	if (!str_ends_with($relative, '.info')) {
		continue;
	}
	$dir = dirname($relative);
	$name = basename($relative, '.info');
	if (in_array("$name.info.yml", $byDir[$dir], true)) {
		continue;
	}
	$info = drupal_parse_info_format((string) file_get_contents($from . '/' . $relative));
	$extensions = array_map(
		static fn(string $f): string => pathinfo($f, PATHINFO_EXTENSION),
		array_filter($byDir[$dir], static fn(string $f): bool => str_starts_with($f, "$name.")),
	);
	$type = LegacyInfoConverter::kind($info, array_values($extensions));
	$result = LegacyInfoConverter::convert($info, $type, $moved, $name);
	if ($type === 'theme' && !in_array("$name.theme", $byDir[$dir], true)) {
		if (in_array('template.php', $byDir[$dir], true)) {
			// a module may include template.php itself, so the theme file loads it once
			file_put_contents(
				$to . '/' . $dir . "/$name.theme",
				"<?php\n\nrequire_once __DIR__ . '/template.php';\n",
			);
		}
	}
	file_put_contents($target . '.yml', LegacyInfoConverter::toYaml($result['info']));
	$converted[] = [
		'name' => $name,
		'path' => $dir,
		'type' => $type,
		'dependencies' => $result['info']['dependencies'] ?? [],
		'dropped' => $result['dropped'],
	];
}

$declared = [];
foreach ($aliasDirs as $newDir => $alias) {
	$declared = array_merge(
		$declared,
		CollisionIngest::declared($to . '/' . $newDir, $alias['modules']),
	);
}
$names = array_values(array_unique(array_merge($names, $declared)));

$coreCollisions = [];
foreach ($aliasDirs as $newDir => $alias) {
	$report = CollisionIngest::apply($to . '/' . $newDir, $names);
	CollisionIngest::aliasModuleLiterals($to . '/' . $newDir);
	CollisionIngest::rowLoads($to . '/' . $newDir);
	CollisionIngest::themeHooks($to . '/' . $newDir);
	CollisionIngest::searchTypes($to . '/' . $newDir);
	$coreCollisions[] = [
		'module' => $alias['alias'],
		'from' => $alias['legacy'],
		'path' => $newDir,
		'renamed' => $report['renamed'],
		'refused' => $report['refused'],
	];
}

if ($renameCollisions) {
	// runs with or without an alias directory: a Drupal 7 caller reaches core's name through its forwarder
	$notSeven = array_filter($files, static fn(string $f): bool => !$era->drupalSeven($f));
	CollisionIngest::forward($to, [...array_keys($aliasDirs), ...$notSeven]);
}

$callers = ['renamed' => 0, 'refused' => []];
if ($aliasDirs !== []) {
	// a later extension's call to one of these names means core's
	$later = array_filter($files, static fn(string $f): bool => $era->of($f) === false);
	$pass = CollisionIngest::apply($to, $names, [...array_keys($aliasDirs), ...$later]);
	$callers = ['renamed' => count($pass['renamed']), 'refused' => $pass['refused']];
}

echo json_encode(
	[
		'files' => count($files),
		'hookInfoWrapped' => $hookInfoWrapped,
		'converted' => $converted,
		'movedModules' => $movedModules,
		'sharedDirectory' => $sharedDirectory,
		'coreCollisions' => $coreCollisions,
		'coreCollisionCallers' => $callers,
		'coreCollisionSkipped' => $collisionSkipped,
	],
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
),
	"\n";

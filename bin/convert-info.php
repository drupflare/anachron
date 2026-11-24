<?php

/**
 * @file
 * Copies a Drupal 7 tree and writes an `.info.yml` beside every `.info` file that has none.
 *
 * Usage: php convert-info.php <source directory> <output directory>
 *
 * The source is only read. The output directory must not exist or must be empty. The `.info` files
 * stay, because the layer reads their `files[]` lists. A JSON report goes to standard output: the
 * extensions converted with their type and dependencies, and what each conversion dropped.
 */

declare(strict_types=1);

use Drupflare\Anachron\Drupal\Extension\HookInfoRewriter;
use Drupflare\Anachron\Drupal\Extension\LegacyInfoConverter;

require_once dirname(__DIR__) . '/src/Drupal/Extension/HookInfoRewriter.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/LegacyInfoConverter.php';
require_once dirname(__DIR__) . '/src/Drupal/functions/common.php';

$from = isset($argv[1]) ? realpath($argv[1]) : false;
$to = $argv[2] ?? null;
if ($from === false || !is_dir($from) || $to === null) {
	fwrite(STDERR, "usage: php convert-info.php <source directory> <output directory>\n");
	exit(2);
}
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

$byDir = [];
foreach ($files as $relative) {
	$byDir[dirname($relative)][] = basename($relative);
}

$converted = [];
$hookInfo = new HookInfoRewriter();
$hookInfoWrapped = [];
$phpExtensions = ['module', 'inc', 'install', 'profile', 'theme'];
foreach ($files as $relative) {
	$target = $to . '/' . $relative;
	if (!is_dir(dirname($target))) {
		mkdir(dirname($target), 0777, true);
	}
	copy($from . '/' . $relative, $target);
	if (in_array(pathinfo($relative, PATHINFO_EXTENSION), $phpExtensions, true)) {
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
	$result = LegacyInfoConverter::convert($info, $type);
	if ($type === 'theme' && !in_array("$name.theme", $byDir[$dir], true)) {
		if (in_array('template.php', $byDir[$dir], true)) {
			copy($from . '/' . $dir . '/template.php', $to . '/' . $dir . "/$name.theme");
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

echo json_encode(
	['files' => count($files), 'hookInfoWrapped' => $hookInfoWrapped, 'converted' => $converted],
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
),
	"\n";

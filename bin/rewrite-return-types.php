<?php

/**
 * @file
 * Copies a module directory and adds the return types a current core requires.
 *
 * Usage: php rewrite-return-types.php <source directory> <output directory>
 *
 * The source is only read. The output directory must not exist or must be empty. A JSON report
 * goes to standard output: the files seen and changed, and every method the rewriter refused.
 */

declare(strict_types=1);

use Drupflare\Anachron\Drupal\CoreReturnTypes;
use Drupflare\Anachron\Drupal\Extension\ExtensionEra;

require_once dirname(__DIR__) . '/src/Php/ReturnTypeRewriter.php';
require_once dirname(__DIR__) . '/src/Drupal/CoreReturnTypes.php';
require_once dirname(__DIR__) . '/src/Drupal/Extension/ExtensionEra.php';

$extensions = ['php', 'module', 'inc', 'install', 'theme', 'engine', 'profile'];
$from = isset($argv[1]) ? realpath($argv[1]) : false;
$to = $argv[2] ?? null;
if ($from === false || !is_dir($from) || $to === null) {
	fwrite(STDERR, "usage: php rewrite-return-types.php <source directory> <output directory>\n");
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
$era = new ExtensionEra(
	$files,
	static fn(string $f): string => (string) file_get_contents($from . '/' . $f),
);

$rewriter = CoreReturnTypes::rewriter();
$sources = [];
$index = [];
foreach ($files as $relative) {
	if (in_array(pathinfo($relative, PATHINFO_EXTENSION), $extensions, true)) {
		$sources[$relative] = (string) file_get_contents($from . '/' . $relative);
		$index += $rewriter->index($sources[$relative]);
	}
}

$changed = [];
$refusals = [];
foreach ($files as $relative) {
	$target = $to . '/' . $relative;
	if (!is_dir(dirname($target))) {
		mkdir(dirname($target), 0777, true);
	}
	if (!isset($sources[$relative]) || $era->passthrough($relative)) {
		copy($from . '/' . $relative, $target);
		continue;
	}
	$found = [];
	$code = $rewriter->rewrite($sources[$relative], $index, $found);
	foreach ($found as $refusal) {
		$refusals[] = ['file' => $relative] + $refusal;
	}
	if ($code !== $sources[$relative]) {
		$changed[] = $relative;
	}
	file_put_contents($target, $code);
}

echo json_encode(
	[
		'files' => count($files),
		'php' => count($sources),
		'changed' => $changed,
		'refusals' => $refusals,
	],
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
),
	"\n";

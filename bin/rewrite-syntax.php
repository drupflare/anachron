<?php

/**
 * @file
 * Copies a module directory and rewrites the syntax PHP removed that the rewriter can fix.
 *
 * Usage: php rewrite-syntax.php <source directory> <output directory>
 *
 * That is the curly string offset, `$s{0}` and `$s {0}`, and the REQUEST_TIME constant, which
 * becomes a call that reads the current request time, and the `array` type of a `$form_state`
 * parameter, which Drupal 11 passes as an object that reads like an array. A use of the constant PHP
 * evaluates at compile time (a parameter default, a constant declaration, a property default)
 * stays as written and is listed under `refused`. The source is only read. The output directory
 * must not exist or must be empty. A JSON report goes to standard output: the files seen and
 * changed, and the refused uses. Every file also goes through `DeprecationRewriter`, which
 * rewrites the forms PHP 8.0 to 8.5 deprecate and lists the ones it refuses under `refused`.
 */

declare(strict_types=1);

use Drupflare\Anachron\Php\DeprecationRewriter;
use Drupflare\Anachron\Php\SyntaxRewriter;

require_once dirname(__DIR__) . '/src/Php/DeprecationRewriter.php';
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

$rewriter = new SyntaxRewriter(
	'\anachron_request_time()',
	['form_state'],
	new DeprecationRewriter(),
);
$changed = [];
$refused = [];
$php = 0;
foreach ($files as $relative) {
	$target = $to . '/' . $relative;
	if (!is_dir(dirname($target))) {
		mkdir(dirname($target), 0777, true);
	}
	if (!in_array(pathinfo($relative, PATHINFO_EXTENSION), $extensions, true)) {
		copy($from . '/' . $relative, $target);
		continue;
	}
	$php++;
	$source = (string) file_get_contents($from . '/' . $relative);
	$fileRefused = [];
	$code = $rewriter->rewrite($source, $fileRefused);
	if ($code !== $source) {
		$changed[] = $relative;
	}
	foreach ($fileRefused as $use) {
		$refused[] = ['file' => $relative] + $use;
	}
	file_put_contents($target, $code);
}

echo json_encode(
	['files' => count($files), 'php' => $php, 'changed' => $changed, 'refused' => $refused],
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
),
	"\n";

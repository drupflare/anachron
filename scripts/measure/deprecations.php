<?php

/**
 * @file
 * Counts the deprecation messages `php -l` prints for the PHP files of a directory.
 *
 * Usage: php scripts/measure/deprecations.php <directory> [--json]
 *
 * Runs `php -d error_reporting=-1 -d display_errors=1 -l` over every file ending in php, module,
 * inc, install, theme, engine or profile, and groups the `Deprecated:` lines by kind. The lint pass
 * reports compile-time deprecations only; a deprecation PHP raises while the code runs is not
 * counted. A file that fails to compile is counted under `fatal`, and the deprecations PHP printed
 * before the failure still count.
 */

declare(strict_types=1);

$extensions = ['php', 'module', 'inc', 'install', 'theme', 'engine', 'profile'];
$root = isset($argv[1]) ? realpath($argv[1]) : false;
if ($root === false || !is_dir($root)) {
	fwrite(STDERR, "usage: php deprecations.php <directory> [--json]\n");
	exit(2);
}

$files = [];
$walk = new RecursiveIteratorIterator(
	new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		static fn(SplFileInfo $file): bool => $file->getFilename() !== '.git',
	),
);
foreach ($walk as $file) {
	if (
		$file->isFile() &&
		!$file->isLink() &&
		in_array(strtolower($file->getExtension()), $extensions, true)
	) {
		$files[] = $file->getPathname();
	}
}
sort($files);

/**
 * Names the kind of a deprecation message, with variable parts folded away.
 */
function kind_of(string $message): string
{
	$message = preg_replace('/^[\w\\\\]+(::\w+)?\(\): /', '', $message) ?? $message;
	if (str_starts_with($message, 'Return type of ')) {
		return 'Return type of a method should be compatible with the internal parent, or #[\ReturnTypeWillChange]';
	}
	return preg_replace('/\$\w+/', '$x', $message) ?? $message;
}

$php = escapeshellarg(PHP_BINARY);
$kinds = [];
$total = 0;
$withAny = 0;
$fatal = 0;
foreach ($files as $path) {
	$command =
		$php .
		' -d error_reporting=-1 -d display_errors=1 -d log_errors=0 -l ' .
		escapeshellarg($path) .
		' 2>&1';
	$output = [];
	exec($command, $output, $status);
	$count = 0;
	foreach ($output as $line) {
		if (preg_match('/^Deprecated: (.*) in .+ on line \d+$/', $line, $match) === 1) {
			$kind = kind_of($match[1]);
			$kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
			$count++;
		}
	}
	$total += $count;
	$withAny += $count > 0 ? 1 : 0;
	$fatal += $status !== 0 ? 1 : 0;
}
arsort($kinds);

$report = [
	'directory' => $root,
	'php' => PHP_VERSION,
	'files' => count($files),
	'filesWithDeprecations' => $withAny,
	'messages' => $total,
	'fatal' => $fatal,
	'kinds' => $kinds,
];
if (in_array('--json', $argv, true)) {
	echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
	exit(0);
}
echo "directory: {$report['directory']}\nphp: {$report['php']}\n";
echo "files: {$report['files']}\nfiles with a deprecation: {$withAny}\n";
echo "messages: {$total}\nfiles that fail to compile: {$fatal}\n";
foreach ($kinds as $kind => $count) {
	echo sprintf("%8d  %s\n", $count, $kind);
}

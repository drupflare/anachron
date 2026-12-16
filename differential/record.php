<?php

/**
 * @file
 * Records what the interpreter that runs this script does with legacy code, with no anachron.
 *
 * Usage: php record.php <output directory>
 *
 * This file stays valid on PHP 5.6 because it runs on every interpreter of the CI matrix: no scalar
 * types, no null coalescing, no short list syntax, no trailing comma in a call. It writes
 * <out>/cases/<name>.out, the output of each case in differential/cases, and <out>/lint.json, the
 * result of `php -l` over each fixture of tests/fixtures/legacy. A fixture must parse on every
 * interpreter inside the PHP range of its era (eras.json), and the script exits 1 when one does not.
 */

$root = dirname(__FILE__);
$out = $root . '/out';
if (isset($argv[1])) {
	$out = $argv[1];
}
$php = escapeshellarg(PHP_BINARY);
foreach ([$out, $out . '/cases'] as $dir) {
	if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
		fwrite(STDERR, "cannot create $dir\n");
		exit(2);
	}
}

foreach (glob($root . '/cases/*.php') as $case) {
	$name = basename($case, '.php');
	$lines = [];
	exec(
		$php . ' -d display_errors=0 -d error_reporting=0 ' . escapeshellarg($case) . ' 2>&1',
		$lines,
		$code
	);
	file_put_contents(
		$out . '/cases/' . $name . '.out',
		implode("\n", $lines) . "\nexit=" . $code . "\n"
	);
}

$eras = json_decode(file_get_contents($root . '/eras.json'), true);
$extensions = ['php', 'module', 'install', 'inc', 'theme', 'engine', 'profile'];
$results = [];
$failures = [];
foreach ($eras as $era => $range) {
	$dir = dirname($root) . '/tests/fixtures/legacy/' . $era;
	if (!is_dir($dir)) {
		continue;
	}
	$inRange =
		version_compare(PHP_VERSION, $range['min'], '>=') &&
		version_compare(PHP_VERSION, $range['max'] . '.99', '<=');
	$walk = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
	);
	foreach ($walk as $file) {
		if (!in_array($file->getExtension(), $extensions)) {
			continue;
		}
		$lint = [];
		exec(
			$php . ' -d display_errors=0 -l ' . escapeshellarg($file->getPathname()) . ' 2>&1',
			$lint,
			$code
		);
		$relative = substr($file->getPathname(), strlen($dir) + 1);
		$results[$era][$relative] = $code === 0;
		if ($inRange && $code !== 0) {
			$failures[] =
				"$era/$relative does not parse on PHP " . PHP_VERSION . ': ' . implode(' ', $lint);
		}
	}
}
file_put_contents(
	$out . '/lint.json',
	json_encode(['php' => PHP_VERSION, 'lint' => $results], JSON_PRETTY_PRINT) . "\n"
);

echo 'PHP ' .
	PHP_VERSION .
	': ' .
	count(glob($out . '/cases/*.out')) .
	' cases recorded, ' .
	count($failures) .
	" fixture parse failures inside an era range\n";
foreach ($failures as $failure) {
	echo "  $failure\n";
}
exit($failures === [] ? 0 : 1);

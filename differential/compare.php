<?php

/**
 * @file
 * Checks anachron's output on this PHP against what old interpreters do with the same code.
 *
 * Usage: php compare.php <baseline directory>
 *
 * The baseline directory holds one directory per interpreter, made by record.php and named by the
 * PHP version, with or without a baseline- prefix. For each case under differential/cases the
 * script needs every baseline from PHP 5.6 to 7.4 to agree, rewrites the case with the syntax and
 * deprecation rewriters, runs it here with the polyfills loaded, and fails when the output differs
 * from the baseline. A case named in known.json is expected to fail for the reason given there, and
 * fails the run once it stops. A baseline from PHP 8.0 or later is reported only, as the code run
 * without anachron. A summary table goes to standard output and to the GitHub step summary when set.
 */

declare(strict_types=1);

use Drupflare\Anachron\Php\DeprecationRewriter;
use Drupflare\Anachron\Php\SyntaxRewriter;

require_once dirname(__DIR__) . '/src/Php/DeprecationRewriter.php';
require_once dirname(__DIR__) . '/src/Php/SyntaxRewriter.php';

/**
 * Runs a PHP file with the interpreter that runs this script and answers what record.php stores.
 *
 * @param string $file
 *   The PHP file.
 * @param string $prepend
 *   A file to load first, or an empty string.
 */
function differential_run(string $file, string $prepend): string
{
	$command = escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d error_reporting=0';
	if ($prepend !== '') {
		$command .= ' -d auto_prepend_file=' . escapeshellarg($prepend);
	}
	exec($command . ' ' . escapeshellarg($file) . ' 2>&1', $lines, $code);
	return implode("\n", $lines) . "\nexit=" . $code . "\n";
}

$root = $argv[1] ?? '';
if (!is_dir($root)) {
	fwrite(STDERR, "usage: php compare.php <baseline directory>\n");
	exit(2);
}
$versions = [];
foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
	$versions[(string) preg_replace('/^baseline-/', '', basename($directory))] = $directory;
}
uksort($versions, 'version_compare');
$era = array_values(
	array_filter(array_keys($versions), fn(string $v) => version_compare($v, '7.5', '<')),
);
$modern = array_values(
	array_filter(array_keys($versions), fn(string $v) => version_compare($v, '8.0', '>=')),
);
$missing = array_diff(['5.6', '7.0', '7.1', '7.2', '7.3', '7.4'], $era);
if ($missing !== []) {
	fwrite(STDERR, 'no baseline for PHP ' . implode(', ', $missing) . " in $root\n");
	exit(2);
}

$polyfills = dirname(__DIR__) . '/src/Php/polyfills.php';
// what `rewrite-syntax.php --php-only` runs
$rewriter = new SyntaxRewriter(
	deprecations: new DeprecationRewriter(),
	legacyCalls: SyntaxRewriter::D7_ARRAY_CALLS,
	numericComparisons: true,
);
$work = sys_get_temp_dir() . '/anachron-differential-compare-' . getmypid();
mkdir($work, 0777, true);
$rows = [];
$failures = [];
$known = json_decode((string) file_get_contents(__DIR__ . '/known.json'), true);
$cases = array_merge(glob(__DIR__ . '/cases/*.php') ?: [], glob(__DIR__ . '/cases/*/*.php') ?: []);
foreach ($cases as $case) {
	$name = substr($case, strlen(__DIR__ . '/cases/'), -4);
	$found = [];
	$expected = null;
	$first = '';
	foreach ($era as $version) {
		$output = (string) file_get_contents($versions[$version] . "/cases/$name.out");
		if ($expected === null) {
			$expected = $output;
			$first = $version;
		} elseif ($output !== $expected) {
			$found[] = "$name: PHP $version differs from PHP $first, so there is no single baseline";
		}
	}
	$file = $work . '/' . str_replace('/', '-', $name) . '.php';
	file_put_contents($file, $rewriter->rewrite((string) file_get_contents($case)));
	$here = differential_run($file, $polyfills);
	$matches = $here === $expected;
	if (!$matches) {
		$found[] =
			"$name: PHP " .
			PHP_VERSION .
			' with anachron prints ' .
			json_encode($here) .
			', the PHP ' .
			$first .
			' to 7.4 baseline prints ' .
			json_encode($expected);
	}
	$native = [];
	foreach ($modern as $version) {
		$output = (string) file_get_contents($versions[$version] . "/cases/$name.out");
		$native[] = $version . ($output === $expected ? ' same' : ' differs');
	}
	$expectedToDiffer = isset($known[$name]);
	if (!$expectedToDiffer) {
		array_push($failures, ...$found);
	} elseif ($found === []) {
		$failures[] = "$name: listed in known.json and now matches, so remove it";
	}
	$result = $found === [] ? 'same' : ($expectedToDiffer ? "known: {$known[$name]}" : 'DIFFERS');
	$rows[] = [$name, $result, implode(', ', $native)];
}

$lines = [
	'| case | anachron on PHP ' .
	PHP_VERSION .
	' against PHP ' .
	$era[0] .
	' to ' .
	$era[count($era) - 1] .
	' | the same code on PHP 8 without anachron |',
	'| --- | --- | --- |',
];
foreach ($rows as [$name, $result, $native]) {
	$lines[] = "| $name | $result | $native |";
}
$table = implode("\n", $lines) . "\n";
echo $table;
if (getenv('GITHUB_STEP_SUMMARY') !== false) {
	file_put_contents((string) getenv('GITHUB_STEP_SUMMARY'), $table, FILE_APPEND);
}
foreach ($failures as $failure) {
	echo "FAIL $failure\n";
}
exit($failures === [] ? 0 : 1);

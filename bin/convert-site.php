<?php

/**
 * @file
 * Converts a Drupal 7 to 12 database into a freshly installed site.
 *
 * Usage: php convert-site.php [--replace] <drupal-web-root> <source.sqlite>
 *
 * The source is only read. A JSON report goes to standard output; docs/conversion.md lists its
 * keys, the options and the state the converted site keeps.
 */

declare(strict_types=1);

use Drupal\Core\Database\Database;
use Drupal\Core\DrupalKernel;
use Drupal\user\Entity\User;
use Drupflare\Anachron\Drupal\Migrate\SiteConverter;
use Symfony\Component\HttpFoundation\Request;

$replace = in_array('--replace', $argv, true);
$argv = array_values(array_diff($argv, ['--replace']));
// the second form is this script calling itself for the rebuild, in a process of its own
$rebuild = count($argv) === 3 && $argv[1] === '--rebuild' && is_file("$argv[2]/autoload.php");
if (!$rebuild && (count($argv) !== 3 || !is_file("$argv[1]/autoload.php") || !is_file($argv[2]))) {
	fwrite(STDERR, "usage: convert-site.php [--replace] <drupal-web-root> <source.sqlite>\n");
	exit(2);
}
$source = $rebuild ? '' : (string) realpath($argv[2]);
chdir($rebuild ? $argv[2] : $argv[1]);
// stdout carries the report alone, so whatever the site prints while working is dropped
ob_start();
try {
	$GLOBALS['conf']['anachron_ignore_core_requirement'] = true;
	$autoloader = require 'autoload.php';
	$request = Request::create('/');
	$kernel = DrupalKernel::createFromRequest($request, $autoloader, 'prod');
	$kernel->boot();
	$kernel->preHandle($request);
	\Drupal::service('account_switcher')->switchTo(User::load(1));
	if ($rebuild) {
		SiteConverter::rebuild();
		ob_end_clean();
		exit(0);
	}
	Database::addConnectionInfo('migrate', 'default', [
		'driver' => 'sqlite',
		'database' => $source,
		'namespace' => 'Drupal\\sqlite\\Driver\\Database\\sqlite',
		'autoload' => 'core/modules/sqlite/src/Driver/Database/sqlite/',
		'prefix' => '',
	]);
	$source = Database::getConnection('default', 'migrate');
	$report = (new SiteConverter($source, $replace))->convert();
	$code = 0;
	$output = [];
	exec(
		escapeshellarg(PHP_BINARY) .
			' -d memory_limit=' .
			escapeshellarg((string) ini_get('memory_limit')) .
			' ' .
			escapeshellarg(__FILE__) .
			' --rebuild ' .
			escapeshellarg((string) getcwd()) .
			' 2>&1',
		$output,
		$failed,
	);
	if ($failed !== 0) {
		$report['skipped']['cache rebuild'] = implode("\n", array_slice($output, -3));
	}
} catch (Throwable $e) {
	// the trail names the module code that was running; arguments are left out
	$trail = [];
	foreach (array_slice($e->getTrace(), 0, 25) as $frame) {
		if (isset($frame['file'])) {
			$trail[] = basename($frame['file']) . ':' . $frame['line'] . ' ' . $frame['function'];
		}
	}
	$report = ['error' => $e->getMessage(), 'trail' => $trail];
	$code = 1;
}
ob_end_clean();
if ($rebuild) {
	fwrite(STDERR, $report['error'] . "\n");
	exit(1);
}
echo json_encode(
	$report,
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR,
),
	"\n";
exit($code);

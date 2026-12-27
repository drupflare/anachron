<?php

/**
 * @file
 * Loads every class under src/ against a real CMS root.
 *
 * A lint pass cannot see a linkage error: a class that fails to implement an abstract method,
 * or extends a class core removed, is lint-clean and fatals the first time it autoloads.
 * Each class loads in its own process so one fatal does not hide the rest.
 *
 * The first argument, or CMS_ROOT, is the path to a CMS tree, only read: a Drupal checkout with
 * vendor/ installed (core in the root or in web/), a Joomla full package or a WordPress release.
 * --cms names which, drupal by default. Each CMS loads src/Php and its own directory.
 */

declare(strict_types=1);

use Drupflare\Anachron\Php\SyntaxRewriter;

$package = dirname(__DIR__);
$args = array_slice($argv, 1);
$only = null;
if (($i = array_search('--class', $args, true)) !== false) {
	$only = $args[$i + 1] ?? null;
	array_splice($args, $i, 2);
}
$cms = 'drupal';
if (($i = array_search('--cms', $args, true)) !== false) {
	$cms = $args[$i + 1] ?? '';
	array_splice($args, $i, 2);
}
// each tree is recognised by a file only it has
$markers = [
	'drupal' => 'vendor/autoload.php',
	'joomla' => 'includes/defines.php',
	'wordpress' => 'wp-includes/version.php',
];
$directories = ['drupal' => 'Drupal', 'joomla' => 'Joomla', 'wordpress' => 'WordPress'];
$root = $args[0] ?? getenv('CMS_ROOT') ?: null;
if ($root === null || !isset($markers[$cms]) || !is_file("$root/{$markers[$cms]}")) {
	fwrite(STDERR, "usage: load-classes.php <root> [--cms drupal|joomla|wordpress]\n");
	exit(2);
}

function bootstrap(string $root, string $package, string $cms): void
{
	error_reporting(E_ALL);
	ini_set('display_errors', '0');
	spl_autoload_register(static function (string $class) use ($package): void {
		$relative = substr($class, strlen('Drupflare\\Anachron\\'));
		$path = $package . '/src/' . str_replace('\\', '/', $relative) . '.php';
		if (str_starts_with($class, 'Drupflare\\Anachron\\') && is_file($path)) {
			require_once $path;
		}
	});
	if ($cms === 'joomla') {
		define('_JEXEC', 1);
		define('JPATH_BASE', $root);
		require $root . '/includes/defines.php';
		// joomla 3 has no libraries/bootstrap.php
		$boot = is_file($root . '/libraries/bootstrap.php')
			? ['bootstrap']
			: ['import.legacy', 'cms'];
		foreach ($boot as $file) {
			require $root . '/libraries/' . $file . '.php';
		}
		require_once $package . '/src/Joomla/bootstrap.php';
	} elseif ($cms === 'wordpress') {
		define('ABSPATH', $root . '/');
		define('WPINC', 'wp-includes');
		// as a host loads it: wordpress 4 declares __autoload(), which php 8 will not compile
		require_once $package . '/src/Php/polyfills.php';
		$compat = tempnam(sys_get_temp_dir(), 'anachron-compat-');
		$source = (string) file_get_contents($root . '/wp-includes/compat.php');
		file_put_contents($compat, (new SyntaxRewriter())->rewrite($source));
		require $compat;
		unlink($compat);
	} else {
		$loader = require $root . '/vendor/autoload.php';
		$docroot = is_dir($root . '/web/core') ? $root . '/web' : $root;
		foreach (glob($docroot . '/core/modules/*', GLOB_ONLYDIR) ?: [] as $dir) {
			$loader->addPsr4('Drupal\\' . basename($dir) . '\\', $dir . '/src');
		}
		foreach (['constants', 'functions'] as $file) {
			$path = $package . '/src/Drupal/' . $file . '.php';
			if (is_file($path)) {
				require_once $path;
			}
		}
	}
	require_once $package . '/src/Php/polyfills.php';
}

if ($only !== null) {
	register_shutdown_function(static function (): void {
		$error = error_get_last();
		if (
			$error !== null &&
			in_array($error['type'], [E_ERROR, E_PARSE, E_COMPILE_ERROR], true)
		) {
			fwrite(STDERR, $error['message'] . "\n");
		}
	});
	bootstrap($root, $package, $cms);
	$loaded =
		class_exists($only) || interface_exists($only) || trait_exists($only) || enum_exists($only);
	exit($loaded ? 0 : 1);
}

$classes = [];
$walk = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator($package . '/src', FilesystemIterator::SKIP_DOTS),
);
foreach ($walk as $file) {
	if (!$file->isFile() || $file->getExtension() !== 'php') {
		continue;
	}
	$relative = substr($file->getPathname(), strlen($package . '/src/'), -4);
	if (
		!str_contains($relative, '/') ||
		basename($relative) === 'polyfills' ||
		str_contains(basename($relative), '-')
	) {
		continue;
	}
	$area = strstr($relative, '/', true);
	if ($area !== 'Php' && $area !== $directories[$cms]) {
		continue;
	}
	// a script that only registers things declares no class to load
	$declares = '/^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+\w/m';
	if (!preg_match($declares, (string) file_get_contents($file->getPathname()))) {
		continue;
	}
	$class = 'Drupflare\\Anachron\\' . str_replace('/', '\\', $relative);
	if (
		preg_match(
			'#^Drupflare\\\\Anachron\\\\Drupal\\\\(functions|constants|bootstrap)(\\\\|$)#',
			$class,
		)
	) {
		continue;
	}
	$classes[] = $class;
}
sort($classes);

// a subclass of a core class that a later release removed; nothing asks for it there
$removedParents = [
	'Drupflare\\Anachron\\Drupal\\Migrate\\FieldInstanceSettings' =>
		'core/modules/field/src/Plugin/migrate/process/d7/FieldInstanceSettings.php',
];

$pass = 0;
$fail = 0;
foreach ($classes as $class) {
	$parent = $removedParents[$class] ?? null;
	if ($parent !== null && !is_file("$root/$parent") && !is_file("$root/web/$parent")) {
		echo "  skip $class: this release does not ship its parent\n";
		continue;
	}
	$output = [];
	$status = 0;
	exec(
		escapeshellarg(PHP_BINARY) .
			' ' .
			escapeshellarg(__FILE__) .
			' ' .
			escapeshellarg($root) .
			' --cms ' .
			escapeshellarg($cms) .
			' --class ' .
			escapeshellarg($class) .
			' 2>&1',
		$output,
		$status,
	);
	if ($status === 0) {
		$pass++;
		echo "  ok   $class\n";
	} else {
		$fail++;
		$message = trim(implode(' ', $output));
		echo "  FAIL $class" . ($message === '' ? '' : " -- $message") . "\n";
	}
}

foreach (
	['each', 'get_magic_quotes_gpc', 'get_magic_quotes_runtime', 'set_magic_quotes_runtime']
	as $name
) {
	$status = 0;
	$output = [];
	exec(
		escapeshellarg(PHP_BINARY) .
			' -r ' .
			escapeshellarg(
				'require ' .
					var_export($package . '/src/Php/polyfills.php', true) .
					'; exit(function_exists(' .
					var_export($name, true) .
					') ? 0 : 1);',
			) .
			' 2>&1',
		$output,
		$status,
	);
	if ($status === 0) {
		$pass++;
		echo "  ok   $name()\n";
	} else {
		$fail++;
		echo "  FAIL $name() is not defined after loading against this core\n";
	}
}

printf("\n%d passed, %d failed (%d classes against %s)\n", $pass, $fail, count($classes), $root);
exit($fail === 0 ? 0 : 1);

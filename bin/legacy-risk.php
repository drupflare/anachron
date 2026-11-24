<?php

/**
 * @file
 * Counts risky legacy code patterns in a directory.
 *
 * Usage: php legacy-risk.php <directory>
 *
 * A JSON report goes to standard output: the files scanned and, per pattern, the count and
 * the first locations. The count is for review; it is not a list of vulnerabilities.
 */

declare(strict_types=1);

use Drupflare\Anachron\Php\LegacyRisk;

require_once dirname(__DIR__) . '/src/Php/LegacyRisk.php';

$dir = isset($argv[1]) ? realpath($argv[1]) : false;
if ($dir === false || !is_dir($dir)) {
	fwrite(STDERR, "usage: php legacy-risk.php <directory>\n");
	exit(2);
}
$scan = new LegacyRisk(['db_query', 'db_query_range', 'db_query_temporary']);
$extensions = ['php', 'module', 'inc', 'install', 'theme', 'engine', 'profile'];
$counts = [];
$where = [];
$files = 0;
$walk = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
);
foreach ($walk as $file) {
	if (!$file->isFile() || !in_array($file->getExtension(), $extensions, true)) {
		continue;
	}
	$files++;
	foreach ($scan->scan((string) file_get_contents($file->getPathname())) as $hit) {
		$counts[$hit['pattern']] = ($counts[$hit['pattern']] ?? 0) + 1;
		if (count($where[$hit['pattern']] ?? []) < 5) {
			$where[$hit['pattern']][] =
				substr($file->getPathname(), strlen($dir) + 1) . ':' . $hit['line'];
		}
	}
}
ksort($counts);
echo json_encode(
	['files' => $files, 'counts' => $counts, 'first' => $where],
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
),
	"\n";

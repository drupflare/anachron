<?php

/**
 * @file
 * Boots a real Drupal site with anachron, enables fixture modules and checks the D7 behaviour.
 *
 * Usage: php smoke/drive.php <site root>
 *
 * The site root holds composer.json, vendor/ and web/, with anachron required and
 * include_hooks_example and compile_alter_example from tests/fixtures/retrofit copied into
 * web/modules/custom. The script exits 1 when any check fails.
 */

declare(strict_types=1);

use Drupal\Core\DrupalKernel;
use Drupflare\Anachron\Drupal\Extension\LegacyAlterModuleHandler;
use Drupflare\Anachron\Drupal\Field\FormatterPluginManager;
use Drupflare\Anachron\Drupal\Field\WidgetPluginManager;
use Symfony\Component\HttpFoundation\Request;

$root = realpath($argv[1] ?? '') ?: '';
if ($root === '' || !is_file($root . '/vendor/autoload.php')) {
	fwrite(STDERR, "usage: php smoke/drive.php <site root>\n");
	exit(2);
}

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
	$failed += $ok ? 0 : 1;
	echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($detail !== '' ? " ($detail)" : '') . "\n";
};

$GLOBALS['conf']['anachron_ignore_core_requirement'] = true;
$autoloader = require $root . '/vendor/autoload.php';
chdir($root . '/web');
$request = Request::create('/');
$kernel = DrupalKernel::createFromRequest($request, $autoloader, 'prod');
$kernel->boot();
$kernel->preHandle($request);

echo 'Drupal ' . \Drupal::VERSION . ' on PHP ' . PHP_VERSION . "\n";
$check(
	'the module handler is anachron\'s',
	\Drupal::moduleHandler() instanceof LegacyAlterModuleHandler,
	get_class(\Drupal::moduleHandler()),
);

$modules = [
	'node',
	'search',
	'include_hooks_example',
	'compile_alter_example',
	'requirements_example',
];
if (\Drupal::service('extension.list.module')->exists('search_node')) {
	$modules[] = 'search_node';
}
\Drupal::service('module_installer')->install($modules);
$check('search is enabled', module_exists('search'));
$check('search.index is a service', \Drupal::hasService('search.index'));

$db = \Drupal::database();
$count = static fn(string $sql): int => (int) $db->query($sql)->fetchField();
search_index(5, 'node', '<h1>Anachron legacy search</h1> words that are indexed');
$check(
	'search_index writes index rows',
	$count("SELECT COUNT(*) FROM {search_index} WHERE sid = 5 AND type = 'node_search'") > 0,
);
$check(
	'search_index writes a dataset row',
	$count("SELECT COUNT(*) FROM {search_dataset} WHERE sid = 5 AND type = 'node_search'") === 1,
);
search_reindex(5, 'node');
$check(
	'search_reindex(sid, module) clears the rows',
	$count("SELECT COUNT(*) FROM {search_index} WHERE sid = 5 AND type = 'node_search'") === 0,
);
search_index(6, 'node', 'second item text');
search_reindex();
$check(
	'search_reindex() clears the whole index',
	$count('SELECT COUNT(*) FROM {search_index}') === 0,
);
$check('search_get_info lists the node search', isset(search_get_info(true)['node_search']));

$check(
	'a hook in MODULE.views.inc runs',
	module_invoke_all('views_probe') === ['file' => 'views.inc'],
);
$check('a hook in MODULE.inc runs', module_invoke_all('plain_probe') === ['file' => 'inc']);
$check('a hook in MODULE.module runs', module_invoke_all('include_probe') === ['file' => 'module']);
$check(
	'hook_module_implements_alter runs',
	!empty($GLOBALS['compile_alter_example_seen']['views_probe']),
);

\Drupal::moduleHandler()->loadAllIncludes('install');
$requirements = module_invoke_all('requirements', 'runtime');
$check(
	'a D7 hook_requirements returns REQUIREMENT_WARNING',
	($requirements['requirements_example_check']['severity'] ?? null) === 1,
	json_encode($requirements['requirements_example_check']['severity'] ?? null),
);

foreach (
	['formatter' => FormatterPluginManager::class, 'widget' => WidgetPluginManager::class]
	as $kind => $class
) {
	$check(
		"the field $kind manager is anachron's",
		\Drupal::service("plugin.manager.field.$kind") instanceof $class,
	);
}

$file = (object) ['filename' => 'big.bin', 'filesize' => 2048];
$check(
	'file_validate_size rejects a file over the limit',
	count(file_validate($file, ['file_validate_size' => [1024]])) === 1,
);
$check(
	'file_validate rejects a validator that is not defined',
	count(file_validate($file, ['no_such_validator' => []])) === 1,
);

echo $failed === 0 ? "all checks passed\n" : "$failed checks failed\n";
exit($failed === 0 ? 0 : 1);

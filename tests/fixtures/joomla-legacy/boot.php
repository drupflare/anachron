<?php

// usage: php boot.php <joomla-root> <fixture.php> [web|cli]; prints repo files loaded outside src/Joomla (@@FILES@@) and the fixture's array (@@RESULT@@)

declare(strict_types=1);

[, $root, $fixture] = $argv;

$config = sys_get_temp_dir() . '/anachron-joomla-legacy-' . getmypid();
mkdir($config, 0700, true);
file_put_contents($config . '/configuration.php', <<<'PHP'
<?php
class JConfig
{
	public $offline = false;
	public $error_reporting = 'default';
	public $debug = false;
	public $sef = false;
	public $secret = 'legacy-suite-secret';
	public $dbtype = 'mysqli';
	public $host = 'localhost';
	public $user = '';
	public $password = '';
	public $db = '';
	public $dbprefix = 'jos_';
	public $tmp_path = '';
	public $log_path = '';
	public $live_site = '';
	public $sitename = 'legacy';
	public $session_handler = 'none';
	public $lifetime = 15;
	public $caching = 0;
	public $cache_handler = 'file';
	public $cache_path = '%CACHE%';
}
PHP);
file_put_contents($config . '/configuration.php', str_replace('%CACHE%', $config . '/cache', file_get_contents($config . '/configuration.php')));
mkdir($config . '/cache', 0700);

register_shutdown_function(static function () use ($config): void {
	$remove = static function (string $dir) use (&$remove): void {
		foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
			is_dir($dir . '/' . $entry) ? $remove($dir . '/' . $entry) : unlink($dir . '/' . $entry);
		}
		rmdir($dir);
	};
	$remove($config);
});

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_GET = ['q' => '  hello  ', 'n' => '7', 'task' => 'display'];
$_REQUEST = $_GET;

define('_JEXEC', 1);
define('JPATH_BASE', $root);
define('JPATH_CONFIGURATION', $config);
define('JPATH_INSTALLATION', $config);

require_once $root . '/includes/defines.php';
// the order of a site that loads anachron at the end of libraries/bootstrap.php, which
// framework.php requires first
require_once $root . '/libraries/bootstrap.php';
require __DIR__ . '/../../../src/Joomla/bootstrap.php';
require_once $root . '/includes/framework.php';

use Joomla\CMS\Factory;

// session aliases from cli/joomla.php; the site application needs the same resolution to start
$container = Factory::getContainer();
$container->alias('session', 'session.cli')
	->alias('JSession', 'session.cli')
	->alias(\Joomla\CMS\Session\Session::class, 'session.cli')
	->alias(\Joomla\Session\Session::class, 'session.cli')
	->alias(\Joomla\Session\SessionInterface::class, 'session.cli');

// the web application gives helpers that need a document (the HTML panes); its messages need a database, so queue tests use cli
if (($argv[3] ?? 'web') === 'cli') {
	Factory::$application = $container->get(\Joomla\Console\Application::class);
} else {
	Factory::$application = $container->get(\Joomla\CMS\Application\SiteApplication::class);
	Factory::getApplication()->loadDocument();
}

$result = require $fixture;

$repo = dirname(__DIR__, 3);
$foreign = array_values(array_filter(
	get_included_files(),
	static fn (string $file): bool => str_starts_with($file, $repo . '/')
		&& !str_starts_with($file, $repo . '/src/Joomla/')
		&& $file !== $repo . '/src/Php/polyfills.php'
		&& !str_starts_with($file, $repo . '/tests/fixtures/joomla-legacy/'),
));

echo PHP_EOL, '@@FILES@@', json_encode($foreign, JSON_THROW_ON_ERROR), PHP_EOL;
echo '@@RESULT@@', json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;

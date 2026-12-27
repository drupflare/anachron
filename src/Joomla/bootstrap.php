<?php

/**
 * @file
 * Wires the Joomla 3 compatibility layer into a Joomla 6 site.
 *
 * Require this once per request, after Joomla's own loader has run and before the application is
 * built; the end of libraries/bootstrap.php is such a place. A later require leaves the database
 * driver and any menu item class already declared as Joomla wrote them.
 */

declare(strict_types=1);

use Drupflare\Anachron\Joomla\CorePatch;

// rewritten code calls the legacy_ helpers these define
require_once dirname(__DIR__) . '/Php/polyfills.php';

// joomla 3 has all of the rest itself, and these would replace its own classes and behaviors
if (defined('JPATH_LIBRARIES') && !is_file(JPATH_LIBRARIES . '/bootstrap.php')) {
	return;
}

// joomla 3 read MenuItem::$params directly and ran with an empty sql_mode
if (defined('JPATH_LIBRARIES')) {
	// not autoloaded: the loader below would ask for CorePatch while loading it
	require_once __DIR__ . '/CorePatch.php';

	spl_autoload_register(static function (string $class): void {
		if (isset(CorePatch::FILES[$class])) {
			CorePatch::load($class, JPATH_LIBRARIES);
		}
	}, prepend: true);
}

// joomla 3 files exit silently unless JPATH_PLATFORM is set; joomla 6 sets it only in compat6.
if (defined('JPATH_ROOT') && !defined('JPATH_PLATFORM')) {
	define('JPATH_PLATFORM', JPATH_ROOT . '/libraries');
}

// installers gate on the version, and compat6's JInstaller arrives with no database. joomla 4 has
// registered both names before this runs and aliases them as soon as the target loads, so they are
// moved in its own alias table
if (defined('_JEXEC') && property_exists('JLoader', 'classAliasesInverse')) {
	$drupflareAliases = new ReflectionProperty(JLoader::class, 'classAliases');
	$drupflareInverse = new ReflectionProperty(JLoader::class, 'classAliasesInverse');
	$drupflareMap = $drupflareAliases->getValue();
	$drupflareBack = $drupflareInverse->getValue();

	foreach (
		[
			'jinstaller' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JInstaller',
			'jversion' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JVersion',
		]
		as $drupflareAlias => $drupflareClass
	) {
		$drupflareBack = array_map(
			static fn(array $names): array => array_values(array_diff($names, [$drupflareAlias])),
			$drupflareBack,
		);
		$drupflareBack[$drupflareClass][] = $drupflareAlias;
		$drupflareMap[$drupflareAlias] = $drupflareClass;
	}

	$drupflareAliases->setValue(null, $drupflareMap);
	$drupflareInverse->setValue(null, $drupflareBack);
}

// joomla 5 and 6 register old class names from a plugin, which may be off or not loaded yet
if (defined('_JEXEC') && defined('JPATH_PLUGINS') && class_exists('JLoader', false)) {
	foreach (['compat', 'compat6'] as $drupflarePlugin) {
		$drupflareCompat = JPATH_PLUGINS . '/behaviour/' . $drupflarePlugin;

		if (is_file($drupflareCompat . '/src/classmap/classmap.php')) {
			require_once $drupflareCompat . '/src/classmap/classmap.php';
		}

		if (is_dir($drupflareCompat . '/classes')) {
			JLoader::registerNamespace('\\Joomla\\CMS', $drupflareCompat . '/classes');
		}
	}
}

$drupflareLegacyClasses = [
	'jrequest' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JRequest',
	'jerror' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JError',
	'jexception' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JException',
	'jstring' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JString',
	'jarrayhelper' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JArrayHelper',
	'jdispatcher' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JDispatcher',
	'jeventdispatcher' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JDispatcher',
	'jresponse' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JResponse',
	'japplication' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JApplication',
	'jarchive' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JArchive',
	'jpane' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JPane',
	'jobservermapper' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JObserver',
	'jtableobservertags' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JObserver',
	'jtableobservercontenthistory' => 'Drupflare\\Anachron\\Joomla\\Legacy\\JObserver',
	'jsite' => 'Joomla\\CMS\\Application\\SiteApplication',
	// gone since joomla 4 and 5
	'joomla\\cms\\mvc\\model\\databaseawaretrait' =>
		'Drupflare\\Anachron\\Joomla\\Legacy\\DatabaseAwareTrait',
	'joomla\\database\\query\\limitableinterface' =>
		'Drupflare\\Anachron\\Joomla\\Legacy\\LimitableInterface',
	'joomla\\database\\query\\preparableinterface' =>
		'Drupflare\\Anachron\\Joomla\\Legacy\\PreparableInterface',
	'jsubmenuhelper' => 'Joomla\\CMS\\HTML\\Helpers\\Sidebar',
];

$drupflareSrc = dirname(__DIR__);

// Own classes load without composer, so a host that requires only this file still works.
spl_autoload_register(static function (string $class) use (
	$drupflareLegacyClasses,
	$drupflareSrc,
): void {
	$name = ltrim($class, '\\');
	$own = 'Drupflare\\Anachron\\';

	if (str_starts_with($name, $own)) {
		$file = $drupflareSrc . '/' . str_replace('\\', '/', substr($name, strlen($own))) . '.php';

		if (is_file($file)) {
			require_once $file;
		}

		return;
	}

	$target = $drupflareLegacyClasses[strtolower($name)] ?? null;

	if ($target !== null) {
		class_alias($target, $name);
	}
});

// a catch on JException does not autoload, so the alias must exist before anything throws.
if (!class_exists('JException', false)) {
	class_alias('Drupflare\\Anachron\\Joomla\\Legacy\\JException', 'JException');
}

$drupflareRegister = __DIR__ . '/Html/register.php';

// register.php calls HTMLHelper at include time; Joomla 6 always has it.
if (is_file($drupflareRegister) && class_exists('Joomla\\CMS\\HTML\\HTMLHelper')) {
	require_once $drupflareRegister;
}

<?php

defined('_JEXEC') or die;

// the fixture is rewritten by CallRewriter before it runs, so these are the calls a Joomla 3 extension makes

$db = new \Joomla\Database\Sqlite\SqliteDriver(['driver' => 'sqlite', 'database' => ':memory:']);
$db->setQuery('CREATE TABLE items (id INTEGER, name TEXT)');
$db->query();
$db->setQuery("INSERT INTO items (id, name) VALUES (1, 'alpha'), (2, 'beta')");
$db->query();

$db->setQuery('SELECT name FROM items ORDER BY id');
$names = $db->loadResultArray();

$own = new class {
	public function getErrorMsg(): string
	{
		return 'own message';
	}
};

return [
	'names' => $names,
	'escaped' => $db->getEscaped("it's"),
	'quoted' => $db->nameQuote('name'),
	'errorNum' => $db->getErrorNum(),
	'errorMsg' => $db->getErrorMsg(),
	'stderr' => $db->stderr(),
	'ownKept' => $own->getErrorMsg(),
	'language' => JPlugin::loadLanguage('plg_system_absent', JPATH_ADMINISTRATOR),
	'menu' => JSite::getMenu() instanceof Joomla\CMS\Menu\SiteMenu,
	'cleaned' => JFilterInput::clean('<b>x</b>', 'string'),
];

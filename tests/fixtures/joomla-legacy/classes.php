<?php

declare(strict_types=1);

use Joomla\CMS\Access\Access;
use Joomla\CMS\Application\ApplicationHelper;
use Joomla\CMS\Filesystem\File;
use Joomla\CMS\Language\LanguageHelper;
use Joomla\CMS\Utility\Utility;
use Joomla\DI\Container;
use Joomla\String\Inflector;

$work = sys_get_temp_dir() . '/anachron-classes-' . getmypid();
mkdir($work, 0700);

$zip = new ZipArchive();
$zip->open($work . '/a.zip', ZipArchive::CREATE);
$zip->addFromString('inside.txt', 'unzipped');
$zip->close();

JArchive::extract($work . '/a.zip', $work . '/out');

file_put_contents(
	$work . '/x.xml',
	'<?xml version="1.0"?><extension type="component"><name>thing</name></extension>',
);

$pane = JPane::getInstance('Tabs');

JObserverMapper::addObserverClassToClass('JTableObserverTags', 'T', ['typeAlias' => 'a.b']);
JTableObserverContenthistory::createObserver(new stdClass(), []);

$model = new class {
	use Joomla\CMS\MVC\Model\DatabaseAwareTrait;
};

$result = [
	'safe' => JApplication::stringURLSafe('Some Title', 'en-GB'),
	'hash' => strlen(JApplication::getHash('seed')),
	'unzipped' => file_get_contents($work . '/out/inside.txt'),
	'name' => File::getName('/a/b/c.txt'),
	'read' => File::read($work . '/out/inside.txt'),
	'actions' => Access::getActions('com_absent'),
	'utilityHash' => strlen(Utility::getHash('seed')),
	'manifest' => ApplicationHelper::parseXMLInstallFile($work . '/x.xml')['name'],
	'framework' => method_exists(Joomla\CMS\HTML\Helpers\Behavior::class, 'framework'),
	'uri' => JRequest::getURI(),
	'gone' => [
		(new Container())->exists('absent'),
		Inflector::getInstance()->toPlural('category'),
		LanguageHelper::isValidTag('de-DE'),
		method_exists(Joomla\CMS\Application\CMSApplication::class, 'isCli'),
		method_exists(Joomla\CMS\Image\Image::class, 'createThumbs'),
		method_exists(Joomla\Database\DatabaseQuery::class, 'castAsChar'),
		interface_exists('Joomla\\Database\\Query\\PreparableInterface'),
		method_exists($model, 'setDbo'),
	],
	'pane' => [
		str_contains($pane->startPane('p') . $pane->startPanel('One', 'one'), 'joomla-tab'),
		str_contains($pane->endPanel() . $pane->endPane(), 'joomla-tab'),
	],
];

array_map(unlink(...), [
	$work . '/a.zip',
	$work . '/x.xml',
	$work . '/out/inside.txt',
]);
rmdir($work . '/out');
rmdir($work);

return $result;

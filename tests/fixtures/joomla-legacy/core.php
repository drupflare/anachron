<?php

declare(strict_types=1);

use Joomla\CMS\Access\Access;
use Joomla\CMS\Component\Router\RouterLegacy;
use Joomla\CMS\Document\Document;
use Joomla\CMS\Factory;
use Joomla\CMS\Menu\MenuItem;
use Joomla\CMS\MVC\View\HtmlView;
use Joomla\Database\Mysql\MysqlDriver;
use Joomla\Database\Mysqli\MysqliDriver;

$item = new MenuItem(['id' => 3, 'params' => '{"page_title":"a"}']);
$read = $item->params->get('page_title');
$isset = isset($item->params);
$item->params = '{"page_title":"b"}';

$app = Factory::getApplication();
(new ReflectionProperty($app, 'document'))->setValue($app, null);

$view = new class extends HtmlView {
	public function __construct() {}
};
$title = 'first';
$view->assignRef('title', $title);
$title = 'second';
$view->assign(['rows' => 2, '_hidden' => 1]);

function LegacysuiteParseRoute(array $segments): array
{
	return ['view' => $segments[0]];
}

$segments = ['itemlist'];
$vars = (new RouterLegacy('Legacysuite'))->parse($segments);

$modes = static fn(object $driver): array => (new ReflectionProperty($driver, 'options'))->getValue(
	$driver,
)['sqlModes'];

return [
	'params' => $read,
	'isset' => $isset,
	'written' => $item->params->get('page_title'),
	'mysqli' => $modes(new MysqliDriver([])),
	'mysql' => $modes(new MysqlDriver([])),
	'uriHost' => Factory::getUri()->getHost(),
	'xml' => (string) Factory::getXml('<a><b>c</b></a>', false)->b,
	'acl' => Factory::getAcl() instanceof Access,
	'view' => [$view->title, $view->rows, isset($view->_hidden), $view->assign('_x', 1)],
	'route' => [$vars, $segments],
	'earlyDocument' => $app->getDocument() instanceof Document,
];

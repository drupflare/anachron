<?php

defined('_JEXEC') or die;

// a component entry file defines these before its controller loads
defined('JPATH_COMPONENT') || define('JPATH_COMPONENT', __DIR__);
defined('JPATH_COMPONENT_SITE') || define('JPATH_COMPONENT_SITE', __DIR__);

jimport('joomla.application.component.controller');
jimport('joomla.application.component.model');

class LegacySuiteModel extends JModelLegacy
{
	public function getItems(): array
	{
		$rows = [(object) ['title' => 'beta', 'weight' => 2], (object) ['title' => 'alpha', 'weight' => 1]];
		JArrayHelper::sortObjects($rows, 'title');

		return array_map(static fn ($row) => JString::strtoupper($row->title), $rows);
	}
}

// a plain view: JViewLegacy needs a site application with a menu, which needs a database
class LegacySuiteView
{
	public function renderItems(array $items): string
	{
		return implode(',', $items);
	}
}

class LegacySuiteController extends JControllerLegacy
{
	public $seen;

	public function display($cachable = false, $urlparams = false)
	{
		$task = JRequest::getCmd('task', 'display');
		$model = new LegacySuiteModel();
		$view = new LegacySuiteView();

		$this->seen = [
			'task' => $task,
			'rendered' => $view->renderItems($model->getItems()),
			'fired' => JDispatcher::getInstance()->trigger('onLegacySuiteRender', ['task' => $task]),
		];

		return $this;
	}
}

Joomla\CMS\Factory::getApplication()->getDispatcher()->addListener(
	'onLegacySuiteRender',
	static function ($event): void {
		$result = $event->getArgument('result') ?? [];
		$result[] = 'rendered:' . $event->getArgument('task');
		$event->setArgument('result', $result);
	},
);

$controller = new LegacySuiteController(['name' => 'legacysuite', 'base_path' => JPATH_BASE . '/cli']);
$controller->display();

return [
	'controllerIsLegacy' => $controller instanceof JControllerLegacy,
	'seen' => $controller->seen,
];

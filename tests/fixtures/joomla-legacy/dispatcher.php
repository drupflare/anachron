<?php

defined('_JEXEC') or die;

jimport('joomla.event.dispatcher');

Joomla\CMS\Factory::getApplication()->getDispatcher()->addListener(
	'onLegacySuitePing',
	static function ($event): void {
		$result = $event->getArgument('result') ?? [];
		$result[] = 'pong:' . $event->getArgument('value');
		$event->setArgument('result', $result);
	},
);

$dispatcher = JDispatcher::getInstance();

return [
	'sameInstance' => $dispatcher === JDispatcher::getInstance(),
	// the name joomla 3 gave it
	'eventDispatcher' => JEventDispatcher::getInstance() === $dispatcher,
	'results' => $dispatcher->trigger('onLegacySuitePing', ['value' => 42]),
	'noListeners' => $dispatcher->trigger('onLegacySuiteNobody', []),
];

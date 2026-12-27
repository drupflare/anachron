<?php

defined('_JEXEC') or die;

jimport('joomla.environment.request');

return [
	'string' => JRequest::getVar('q', '', 'default', 'STRING'),
	'raw' => JRequest::getString('q', '', 'default', 2),
	'trimmed' => JRequest::getString('q', '', 'default', 0),
	'untrimmedWithMaskOne' => JRequest::getString('q', '', 'default', 1),
	'int' => JRequest::getInt('n'),
	'missingInt' => JRequest::getInt('absent', 5),
	'cmd' => JRequest::getCmd('task', 'none'),
	'method' => JRequest::getMethod(),
	'all' => JRequest::get('default', 0),
	'previous' => JRequest::setVar('q', 'changed', 'get'),
	'afterSet' => JRequest::getVar('q', '', 'get', 'STRING', 1),
	'applicationSees' => Joomla\CMS\Factory::getApplication()->getInput()->get('q', '', 'raw'),
	'superglobals' => [$_GET['q'], $_REQUEST['q']],
	'overwriteFalseKeeps' => JRequest::setVar('q', 'kept', 'get', false) === 'changed'
		&& JRequest::getVar('q', '', 'get', 'STRING', 1) === 'changed',
];

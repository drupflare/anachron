<?php

defined('_JEXEC') or die;

jimport('joomla.error.error');

$thrown = null;

try {
	JError::raiseError(500, 'fatal legacy error');
} catch (JException $e) {
	$thrown = ['class' => get_class($e), 'code' => $e->getCode(), 'message' => $e->getMessage()];
}

JError::raiseWarning(10, 'legacy warning');
JError::raiseNotice(20, 'legacy notice');

$first = JError::getError();

return [
	'thrown' => $thrown,
	'isError' => JError::isError($first),
	'isErrorOnString' => JError::isError('plain'),
	'firstMessage' => $first instanceof JException ? $first->getMessage() : null,
	'stackSize' => count(JError::getErrors()),
	'queue' => Joomla\CMS\Factory::getApplication()->getMessageQueue(),
];

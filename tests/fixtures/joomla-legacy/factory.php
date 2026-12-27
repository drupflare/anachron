<?php

defined('_JEXEC') or die;

return [
	'sitename' => JFactory::getConfig()->get('sitename'),
	'appIsSameAsFactory' => JFactory::getApplication() === Joomla\CMS\Factory::getApplication(),
	'missingKeyReturnsKey' => JText::_('LEGACY_SUITE_UNKNOWN_KEY'),
	'filterInputClean' => JFilterInput::getInstance()->clean('<b>bold</b>', 'string'),
	'siteAliasTarget' => (new ReflectionClass('JSite'))->getName(),
	'subMenuEntries' => (function () {
		JSubMenuHelper::addEntry('Legacy Articles', 'index.php?option=com_legacy');

		return count(JSubMenuHelper::getEntries());
	})(),
	'responseBodyRoundTrip' => (function () {
		JResponse::setBody('abc');
		JResponse::appendBody('def');

		return JResponse::getBody();
	})(),
];

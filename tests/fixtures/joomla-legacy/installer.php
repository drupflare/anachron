<?php

defined('_JEXEC') or die;

return [
	// building one reads the extensions table, so only the site rows exercise the constructor
	'installer' => (new ReflectionClass('JInstaller'))->getName(),
	'chosenIsSilent' => JHtml::_('formbehavior.chosen', 'select') === null,
	// the two checks fabrik's installer makes
	'passesJoomla3Gates' => version_compare((new JVersion())->RELEASE, '3.8', '>=') &&
		version_compare((new JVersion())->RELEASE, '4.0', '<'),
	'currentNameTellsTheTruth' => (new Joomla\CMS\Version())->getShortVersion() !== (new JVersion())->getShortVersion(),
];

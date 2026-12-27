<?php

defined('_JEXEC') or die;

class LegacydemoModelItems extends JModelLegacy
{
	public function getItems()
	{
		$db = JFactory::getDbo();
		$db->setQuery('SELECT id, title FROM #__legacydemo ORDER BY id DESC');

		return $db->loadObjectList();
	}
}

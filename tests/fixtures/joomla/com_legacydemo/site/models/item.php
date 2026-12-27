<?php

defined('_JEXEC') or die;

class LegacydemoModelItem extends JModelLegacy
{
	public function save($data)
	{
		JTable::addIncludePath(JPATH_ADMINISTRATOR . '/components/com_legacydemo/tables');
		$table = JTable::getInstance('Demo', 'LegacydemoTable');

		if (!$table->bind($data) || !$table->store()) {
			$this->setError($table->getError());

			return false;
		}

		return true;
	}
}

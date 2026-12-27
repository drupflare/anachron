<?php

defined('_JEXEC') or die;

class LegacydemoTableDemo extends JTable
{
	public function __construct($db)
	{
		parent::__construct('#__legacydemo', 'id', $db);
	}
}

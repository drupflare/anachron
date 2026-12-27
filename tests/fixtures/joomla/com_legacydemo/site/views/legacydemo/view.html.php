<?php

defined('_JEXEC') or die;

class LegacydemoViewLegacydemo extends JViewLegacy
{
	public function display($tpl = null)
	{
		$this->items = $this->get('Items');
		JHtml::_('behavior.tooltip');

		parent::display($tpl);
	}
}

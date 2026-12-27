<?php

defined('_JEXEC') or die;

class LegacydemoViewItems extends JViewLegacy
{
	public function display($tpl = null)
	{
		$this->items = $this->get('Items');
		JHtml::_('behavior.tooltip');
		JHtml::_('sliders.start', 'legacydemo-admin-sliders');
		JHtml::_('sliders.panel', JText::_('COM_LEGACYDEMO_LIST_PANEL'), 'legacydemo-admin-list');

		parent::display($tpl);
	}
}

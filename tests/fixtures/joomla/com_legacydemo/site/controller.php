<?php

defined('_JEXEC') or die;

class LegacydemoController extends JControllerLegacy
{
	public function save()
	{
		if (JFactory::getUser()->guest) {
			JError::raiseWarning(403, JText::_('COM_LEGACYDEMO_LOGIN_REQUIRED'));
			$this->setRedirect(JRoute::_('index.php?option=com_legacydemo', false));

			return;
		}

		$model = $this->getModel('Item');
		$data = array('title' => JRequest::getString('title'));

		if ($model->save($data)) {
			$this->setRedirect(JRoute::_('index.php?option=com_legacydemo', false), JText::_('COM_LEGACYDEMO_SAVED'));
		} else {
			JError::raiseWarning(500, $model->getError());
			$this->setRedirect(JRoute::_('index.php?option=com_legacydemo&view=form', false));
		}
	}
}

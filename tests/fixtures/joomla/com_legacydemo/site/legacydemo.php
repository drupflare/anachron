<?php

defined('_JEXEC') or die;

$controller = JControllerLegacy::getInstance('Legacydemo');
$controller->execute(JRequest::getCmd('task'));
$controller->redirect();

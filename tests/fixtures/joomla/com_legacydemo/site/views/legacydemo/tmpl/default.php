<?php

defined('_JEXEC') or die;

JHtml::_('sliders.start', 'legacydemo-sliders');
JHtml::_('sliders.panel', JText::_('COM_LEGACYDEMO_LIST_PANEL'), 'legacydemo-list');
?>
<h1><?php echo JText::_('COM_LEGACYDEMO_TITLE'); ?></h1>
<ul class="legacydemo-list">
<?php foreach ($this->items as $item) : ?>
	<li><span class="hasTooltip" title="<?php echo htmlspecialchars($item->title); ?>"><?php echo htmlspecialchars($item->title); ?></span></li>
<?php endforeach; ?>
</ul>
<?php JHtml::_('sliders.end'); ?>
<a href="<?php echo JRoute::_('index.php?option=com_legacydemo&view=form'); ?>"><?php echo JText::_('COM_LEGACYDEMO_NEW'); ?></a>
<!-- legacydemo:end -->

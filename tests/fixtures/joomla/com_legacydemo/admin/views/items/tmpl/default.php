<?php

defined('_JEXEC') or die;
?>
<h1><?php echo JText::_('COM_LEGACYDEMO_ADMIN_TITLE'); ?></h1>
<table class="table">
<?php foreach ($this->items as $item) : ?>
	<tr><td><?php echo (int) $item->id; ?></td><td class="hasTooltip" title="<?php echo htmlspecialchars($item->title); ?>"><?php echo htmlspecialchars($item->title); ?></td></tr>
<?php endforeach; ?>
</table>
<?php JHtml::_('sliders.end'); ?>
<!-- legacydemo:end -->

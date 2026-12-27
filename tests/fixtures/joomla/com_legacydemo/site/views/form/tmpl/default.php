<?php

defined('_JEXEC') or die;
?>
<h1><?php echo JText::_('COM_LEGACYDEMO_FORM_TITLE'); ?></h1>
<form action="<?php echo JRoute::_('index.php?option=com_legacydemo&task=save'); ?>" method="post" id="legacydemo-form">
	<label for="title"><?php echo JText::_('COM_LEGACYDEMO_FIELD_TITLE'); ?></label>
	<input type="text" name="title" id="title" value="" size="40" />
	<button type="submit"><?php echo JText::_('JSUBMIT'); ?></button>
</form>
<!-- legacydemo:end -->

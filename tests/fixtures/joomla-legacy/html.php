<?php

defined('_JEXEC') or die;

jimport('joomla.html.html');

// behavior helpers that need a web document throw under the CLI application; record that, do not hide it
$attempt = static function (callable $call): string {
	try {
		$call();

		return 'ok';
	} catch (Throwable $e) {
		return 'threw: ' . $e->getMessage();
	}
};

return [
	'behaviorTooltip' => $attempt(static fn () => JHtml::_('behavior.tooltip', '.hasTip')),
	'behaviorFormvalidation' => $attempt(static fn () => JHtml::_('behavior.formvalidation')),
	'behaviorFramework' => $attempt(static fn () => JHtml::_('behavior.framework')),
	'sliderStart' => is_string(JHtml::_('sliders.start', 'pane-sliders')),
	'sliderPanel' => is_string(JHtml::_('sliders.panel', 'First', 'first-id')),
	'sliderEnd' => is_string(JHtml::_('sliders.end')),
	'tabStart' => is_string(JHtml::_('tabs.start', 'tabs-id')),
	'tabPanel' => is_string(JHtml::_('tabs.panel', 'Second', 'second-id')),
	'tabEnd' => is_string(JHtml::_('tabs.end')),
];

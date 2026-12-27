<?php

declare(strict_types=1);

use Drupflare\Anachron\Joomla\Html\LegacyBehavior;
use Drupflare\Anachron\Joomla\Html\LegacyPane;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Layout\LayoutHelper;

// none of these keys exist in joomla 6, so no native helper is shadowed; chosen is the exception below
HTMLHelper::register('behavior.tooltip', [LegacyBehavior::class, 'tooltip']);
HTMLHelper::register('behavior.modal', [LegacyBehavior::class, 'modal']);
HTMLHelper::register('behavior.formvalidation', [LegacyBehavior::class, 'formvalidation']);
HTMLHelper::register('behavior.framework', [LegacyBehavior::class, 'framework']);
HTMLHelper::register('sliders.start', [LegacyPane::class, 'sliderStart']);
HTMLHelper::register('sliders.panel', [LegacyPane::class, 'sliderPanel']);
HTMLHelper::register('sliders.end', [LegacyPane::class, 'sliderEnd']);
HTMLHelper::register('tabs.start', [LegacyPane::class, 'tabStart']);
HTMLHelper::register('tabs.panel', [LegacyPane::class, 'tabPanel']);
HTMLHelper::register('tabs.end', [LegacyPane::class, 'tabEnd']);
HTMLHelper::register(
	'batch.language',
	static fn(): string => LayoutHelper::render('joomla.html.batch.language', []),
);
HTMLHelper::register(
	'batch.tag',
	static fn(): string => LayoutHelper::render('joomla.html.batch.tag', []),
);
// joomla 6 still has this helper but no longer ships the asset it asks for; the select stays native
HTMLHelper::register('formbehavior.chosen', static function (): void {});

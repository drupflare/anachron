<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Html;

use Joomla\CMS\HTML\Helpers\Bootstrap;
use Joomla\CMS\HTML\Helpers\UiTab;

/**
 * Joomla 3 sliders.* and tabs.* keys, served by the Joomla 6 accordion and tab set.
 *
 * The J3 panel() call has no group argument and closes the open panel itself, so this class keeps
 * the group last started and whether a panel is open in it.
 */
final class LegacyPane
{
	/**
	 * Group last started with sliders.start.
	 *
	 * @var string
	 */
	private static string $slider = '';

	/**
	 * Whether a slider panel is open.
	 *
	 * @var bool
	 */
	private static bool $sliderOpen = false;

	/**
	 * Tab set last started with tabs.start.
	 *
	 * @var string
	 */
	private static string $tabset = '';

	/**
	 * Whether a tab panel is open.
	 *
	 * @var bool
	 */
	private static bool $tabOpen = false;

	/**
	 * Opens an accordion group.
	 *
	 * @param string $group
	 *   Id of the group. Panels added later belong to it.
	 */
	public static function sliderStart(string $group = 'sliders'): string
	{
		self::$slider = $group;
		self::$sliderOpen = false;

		// parent makes the group exclusive, as the MooTools accordion was
		return Bootstrap::startAccordion($group, ['parent' => true]);
	}

	/**
	 * Closes the open slider panel, if any, and opens the next one.
	 *
	 * @param string $text
	 *   Panel heading.
	 * @param string $id
	 *   Id of the panel.
	 */
	public static function sliderPanel(string $text, string $id): string
	{
		$close = self::$sliderOpen ? Bootstrap::endSlide() : '';
		self::$sliderOpen = true;

		return $close . Bootstrap::addSlide(self::$slider, $text, $id);
	}

	/**
	 * Closes the open slider panel, if any, and the accordion group.
	 */
	public static function sliderEnd(): string
	{
		$close = self::$sliderOpen ? Bootstrap::endSlide() : '';
		self::$sliderOpen = false;

		return $close . Bootstrap::endAccordion();
	}

	/**
	 * Opens a tab set.
	 *
	 * @param string $group
	 *   Id of the tab set. Panels added later belong to it.
	 */
	public static function tabStart(string $group = 'tabs'): string
	{
		self::$tabset = $group;
		self::$tabOpen = false;

		return UiTab::startTabSet($group);
	}

	/**
	 * Closes the open tab panel, if any, and opens the next one.
	 *
	 * @param string $text
	 *   Tab title.
	 * @param string $id
	 *   Id of the tab.
	 */
	public static function tabPanel(string $text, string $id): string
	{
		$close = self::$tabOpen ? UiTab::endTab() : '';
		self::$tabOpen = true;

		return $close . UiTab::addTab(self::$tabset, $id, $text);
	}

	/**
	 * Closes the open tab panel, if any, and the tab set.
	 */
	public static function tabEnd(): string
	{
		$close = self::$tabOpen ? UiTab::endTab() : '';
		self::$tabOpen = false;

		return $close . UiTab::endTabSet();
	}
}

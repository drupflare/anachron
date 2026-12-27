<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Drupflare\Anachron\Joomla\Html\LegacyPane;

/**
 * The JPane object Joomla 2.5 extensions still call, drawn with the Joomla 6 accordion and tab set.
 */
final class JPane
{
	private function __construct(private readonly bool $tabs) {}

	/**
	 * Gives a pane of tabs or of sliders.
	 */
	public static function getInstance(string $behavior = 'Tabs'): self
	{
		return new self(strtolower($behavior) === 'tabs');
	}

	/**
	 * Opens the set.
	 */
	public function startPane(string $id): string
	{
		return $this->tabs ? LegacyPane::tabStart($id) : LegacyPane::sliderStart($id);
	}

	/**
	 * Opens a panel.
	 */
	public function startPanel(string $text, string $id): string
	{
		return $this->tabs ? LegacyPane::tabPanel($text, $id) : LegacyPane::sliderPanel($text, $id);
	}

	/**
	 * A panel closes when the next one opens or the set ends.
	 */
	public function endPanel(): string
	{
		return '';
	}

	/**
	 * Closes the set.
	 */
	public function endPane(): string
	{
		return $this->tabs ? LegacyPane::tabEnd() : LegacyPane::sliderEnd();
	}
}

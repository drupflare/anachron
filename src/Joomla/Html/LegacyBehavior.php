<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Html;

use Joomla\CMS\HTML\Helpers\Behavior;
use Joomla\CMS\HTML\Helpers\Bootstrap;
use Joomla\CMS\HTML\Helpers\Jquery;

/**
 * Joomla 3 behavior.* keys, served by the Joomla 6 helpers that replaced them.
 *
 * Joomla 6 has no MooTools. framework() loads jQuery and core.js only, so MooTools code that a
 * legacy extension runs by hand will not run. Extra arguments that J3 callers pass are ignored.
 */
final class LegacyBehavior
{
	/**
	 * Loads the Bootstrap tooltip for a selector.
	 *
	 * @param string $selector
	 *   Selector of the elements that get a tooltip. The J3 default is `.hasTip`.
	 * @param array<string, mixed> $params
	 *   Tooltip options, passed through to Bootstrap::tooltip().
	 */
	public static function tooltip(string $selector = '.hasTip', array $params = []): void
	{
		Bootstrap::tooltip($selector, $params);
	}

	/**
	 * Loads the Bootstrap modal for a selector.
	 *
	 * @param string $selector
	 *   Selector of the modal trigger. The J3 default is `a.modal`.
	 * @param array<string, mixed> $params
	 *   Modal options, passed through to Bootstrap::modal().
	 */
	public static function modal(string $selector = 'a.modal', array $params = []): void
	{
		Bootstrap::modal($selector, $params);
	}

	/**
	 * Loads the form validator that replaces the J3 formvalidation script.
	 */
	public static function formvalidation(): void
	{
		Behavior::formvalidator();
	}

	/**
	 * Loads jQuery and core.js in place of the MooTools framework.
	 */
	public static function framework(): void
	{
		Jquery::framework();
		Behavior::core();
	}
}

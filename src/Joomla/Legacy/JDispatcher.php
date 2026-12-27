<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Joomla\CMS\Factory;

/**
 * Joomla 3 JDispatcher: trigger() runs the event on the application's dispatcher.
 */
class JDispatcher
{
	/**
	 * The shared dispatcher.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Returns the shared dispatcher.
	 *
	 * @return self
	 *   The shared instance.
	 */
	public static function getInstance(): self
	{
		return self::$instance ??= new self();
	}

	/**
	 * Triggers an event and returns each listener's result.
	 *
	 * @return array<int, mixed>
	 *   Each listener's result.
	 */
	public function trigger($event, $args = [])
	{
		return Factory::getApplication()->triggerEvent($event, $args);
	}
}

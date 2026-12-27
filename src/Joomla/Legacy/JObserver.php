<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

/**
 * The Joomla 3 table observer registrations for tags and content history.
 *
 * Joomla 6 drives both from interfaces on the table class, so a registration here does nothing: the
 * extension saves its rows, without tags or history.
 */
final class JObserver
{
	/**
	 * Takes the registration and drops it.
	 */
	public static function addObserverClassToClass(mixed ...$args): void {}

	/**
	 * Takes the request for an observer and gives none.
	 */
	public static function createObserver(mixed ...$args): ?object
	{
		return null;
	}
}

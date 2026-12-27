<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla\Legacy;

use Joomla\CMS\Factory;

/**
 * Joomla 3 JError over exceptions and the application message queue.
 *
 * An E_ERROR throws. A warning or notice goes to the message queue as a 'warning' or 'notice'
 * message and returns. Every raised error also joins the stack that getError() reads.
 */
final class JError
{
	/**
	 * Raised errors, oldest first.
	 *
	 * @var list<JException>
	 */
	private static array $stack = [];

	/**
	 * Tells whether a value is an error object.
	 *
	 * @return bool
	 *   True for a JException.
	 */
	public static function isError($object)
	{
		return $object instanceof JException;
	}

	/**
	 * Returns the oldest raised error.
	 *
	 * @return JException|false
	 *   The error, or false when none was raised.
	 */
	public static function getError($unset = false)
	{
		if (self::$stack === []) {
			return false;
		}

		return $unset ? array_shift(self::$stack) : self::$stack[0];
	}

	/**
	 * Returns every raised error, oldest first.
	 *
	 * @return list<JException>
	 *   Every raised error, oldest first.
	 */
	public static function getErrors()
	{
		return self::$stack;
	}

	/**
	 * Adds an error to the stack.
	 *
	 * @return void
	 */
	public static function addToStack(JException $e)
	{
		self::$stack[] = $e;
	}

	/**
	 * Raises an error at a level; E_ERROR throws, other levels enqueue a message.
	 *
	 * @return void
	 */
	public static function raise($level, $code, $msg, $info = null, $backtrace = false)
	{
		$exception = new JException($msg, $code, $level, $info, $backtrace);
		self::addToStack($exception);

		if ($level === E_ERROR) {
			throw $exception;
		}

		$type = match ($level) {
			E_WARNING => 'warning',
			E_NOTICE => 'notice',
			default => 'message',
		};

		Factory::getApplication()->enqueueMessage($msg, $type);
	}

	/**
	 * Raises a fatal error, which throws.
	 *
	 * @return void
	 */
	public static function raiseError($code, $msg, $info = null)
	{
		self::raise(E_ERROR, $code, $msg, $info, true);
	}

	/**
	 * Raises a warning, which enqueues a 'warning' message.
	 *
	 * @return void
	 */
	public static function raiseWarning($code, $msg, $info = null)
	{
		self::raise(E_WARNING, $code, $msg, $info);
	}

	/**
	 * Raises a notice, which enqueues a 'notice' message.
	 *
	 * @return void
	 */
	public static function raiseNotice($code, $msg, $info = null)
	{
		self::raise(E_NOTICE, $code, $msg, $info);
	}
}

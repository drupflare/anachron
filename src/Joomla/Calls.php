<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Joomla;

use Joomla\CMS\Factory;
use Joomla\CMS\Filter\InputFilter;

/**
 * The Joomla 3 database methods Joomla 6 removed, as static helpers.
 *
 * `Rewrite\CallRewriter` sends `$db->query()` here as `Calls::query($db)`. Each helper calls the
 * receiver's own method of that name when it has one, so a model, table or mysqli object keeps its
 * behaviour. Otherwise it runs the Joomla 6 method that replaced it. Joomla 6 throws where Joomla 3
 * recorded an error, so the two error accessors answer 0 and ''.
 */
final class Calls
{
	/**
	 * Runs the statement set on the receiver, as Joomla 3 `query()` did.
	 *
	 * @param mixed $receiver
	 *   The database object.
	 * @param mixed ...$args
	 *   The arguments, passed on unchanged.
	 *
	 * @return mixed
	 *   What the receiver's method returns.
	 */
	public static function query(mixed $receiver, mixed ...$args): mixed
	{
		return self::call($receiver, 'query', 'execute', $args);
	}

	/**
	 * Gives the last error message, which Joomla 6 no longer records.
	 *
	 * @param mixed $receiver
	 *   The database object.
	 * @param mixed ...$args
	 *   The arguments, passed on when the receiver has the method.
	 *
	 * @return mixed
	 *   The receiver's message, or an empty string.
	 */
	public static function getErrorMsg(mixed $receiver, mixed ...$args): mixed
	{
		return is_callable([$receiver, 'getErrorMsg']) ? $receiver->getErrorMsg(...$args) : '';
	}

	/**
	 * Gives the last error number, which Joomla 6 no longer records.
	 *
	 * @param mixed $receiver
	 *   The database object.
	 * @param mixed ...$args
	 *   The arguments, passed on when the receiver has the method.
	 *
	 * @return mixed
	 *   The receiver's number, or 0.
	 */
	public static function getErrorNum(mixed $receiver, mixed ...$args): mixed
	{
		return is_callable([$receiver, 'getErrorNum']) ? $receiver->getErrorNum(...$args) : 0;
	}

	/**
	 * The running minor release at patch 99, which is what an installer is told.
	 */
	public static function installerVersion(): string
	{
		return preg_replace('/^(\d+\.\d+)\..*$/', '$1.99', JVERSION);
	}

	/**
	 * Tells whether an extension, or the class that stands in for it, is there.
	 *
	 * @param mixed $name
	 *   The extension name.
	 */
	public static function extensionLoaded(mixed $name): bool
	{
		// the worker provides finfo as a class with no fileinfo extension behind it
		return extension_loaded((string) $name) ||
			(strtolower((string) $name) === 'fileinfo' && class_exists('finfo'));
	}

	/**
	 * Loads a language file, as a static Joomla 3 `JPlugin::loadLanguage()` call did.
	 */
	public static function loadLanguage(
		string $extension = '',
		string $basePath = JPATH_ADMINISTRATOR,
	): bool {
		return Factory::getLanguage()->load(strtolower($extension), $basePath);
	}

	/**
	 * Gives the site menu, as a static Joomla 3 `JSite::getMenu()` call did.
	 */
	public static function getMenu(): mixed
	{
		return Factory::getApplication()->getMenu('site');
	}

	/**
	 * Filters a value, as a static Joomla 3 `JFilterInput::clean()` call did.
	 */
	public static function clean(mixed $source, string $type = 'string'): mixed
	{
		return InputFilter::getInstance()->clean($source, $type);
	}

	/**
	 * Tells whether an application is the site, as Joomla 3 `isSite()` did.
	 *
	 * @param mixed $receiver
	 *   The application, or an object with its own isSite().
	 * @param mixed ...$args
	 *   The call's arguments.
	 *
	 * @return mixed
	 *   The receiver's own answer, or whether it is the site client.
	 */
	public static function isSite(mixed $receiver, mixed ...$args): mixed
	{
		return is_callable([$receiver, 'isSite'])
			? $receiver->isSite(...$args)
			: $receiver->isClient('site');
	}

	/**
	 * Tells whether an application is the administrator, as Joomla 3 `isAdmin()` did.
	 *
	 * @param mixed $receiver
	 *   The application, or an object with its own isAdmin().
	 * @param mixed ...$args
	 *   The call's arguments.
	 *
	 * @return mixed
	 *   The receiver's own answer, or whether it is the administrator client.
	 */
	public static function isAdmin(mixed $receiver, mixed ...$args): mixed
	{
		return is_callable([$receiver, 'isAdmin'])
			? $receiver->isAdmin(...$args)
			: $receiver->isClient('administrator');
	}

	/**
	 * Gives the error text, which Joomla 6 no longer records.
	 *
	 * @param mixed $receiver
	 *   The database object.
	 * @param mixed ...$args
	 *   The arguments, passed on when the receiver has the method.
	 *
	 * @return mixed
	 *   The receiver's text, or an empty string.
	 */
	public static function stderr(mixed $receiver, mixed ...$args): mixed
	{
		return is_callable([$receiver, 'stderr']) ? $receiver->stderr(...$args) : '';
	}

	/**
	 * Quotes a name for the database, as Joomla 3 `nameQuote()` did.
	 *
	 * @param mixed $receiver
	 *   The database object.
	 * @param mixed ...$args
	 *   The arguments, passed on unchanged.
	 *
	 * @return mixed
	 *   The quoted name.
	 */
	public static function nameQuote(mixed $receiver, mixed ...$args): mixed
	{
		return self::call($receiver, 'nameQuote', 'quoteName', $args);
	}

	/**
	 * Escapes a value for the database, as Joomla 3 `getEscaped()` did.
	 *
	 * @param mixed $receiver
	 *   The database object.
	 * @param mixed ...$args
	 *   The arguments, passed on unchanged.
	 *
	 * @return mixed
	 *   The escaped value.
	 */
	public static function getEscaped(mixed $receiver, mixed ...$args): mixed
	{
		return self::call($receiver, 'getEscaped', 'escape', $args);
	}

	/**
	 * Gives one column of the result, as Joomla 3 `loadResultArray()` did.
	 *
	 * @param mixed $receiver
	 *   The database object.
	 * @param mixed ...$args
	 *   The arguments, passed on unchanged.
	 *
	 * @return mixed
	 *   The column values.
	 */
	public static function loadResultArray(mixed $receiver, mixed ...$args): mixed
	{
		return self::call($receiver, 'loadResultArray', 'loadColumn', $args);
	}

	/**
	 * Calls the receiver's own method, or the Joomla 6 method that replaced it.
	 *
	 * @param mixed $receiver
	 *   The database object.
	 * @param string $method
	 *   The method the receiver may have.
	 * @param string $replacement
	 *   The Joomla 6 method to run otherwise.
	 * @param array<int|string, mixed> $args
	 *   The arguments, in order or by name.
	 *
	 * @return mixed
	 *   What the method returns.
	 */
	private static function call(
		mixed $receiver,
		string $method,
		string $replacement,
		array $args,
	): mixed {
		return is_callable([$receiver, $method])
			? $receiver->{$method}(...$args)
			: $receiver->{$replacement}(...$args);
	}
}

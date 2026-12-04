<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Http;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Request-scoped response headers that Drupal 7 code added with drupal_add_http_header().
 */
final class LegacyResponseHeaders implements EventSubscriberInterface
{
	/**
	 * Keyed by lowercase name. Each entry holds the preferred name and the value, or false to unset.
	 *
	 * @var array<string, array{string, string|false}>
	 */
	private static array $headers = [];

	/**
	 * Subscribes the header application to the kernel response event.
	 *
	 * @return array<string, array{string, int}>
	 *   The event subscriptions.
	 */
	public static function getSubscribedEvents(): array
	{
		return [KernelEvents::RESPONSE => ['onResponse', 0]];
	}

	/**
	 * Stores a header for the request, appending to an existing value when asked.
	 */
	public static function add(string $name, string|false $value, bool $append = false): void
	{
		$key = strtolower($name);
		if ($value === false) {
			self::$headers[$key] = [$name, false];
		} elseif ($append && isset(self::$headers[$key]) && self::$headers[$key][1] !== false) {
			self::$headers[$key][1] .= ',' . $value;
		} else {
			self::$headers[$key] = [$name, $value];
		}
	}

	/**
	 * Returns one stored header value, or every value when no name is given.
	 *
	 * @return string|false|null|array<string, string|false>
	 *   The value, false when unset, null when not set, or the values keyed by lowercase name.
	 */
	public static function get(?string $name = null): string|false|null|array
	{
		if ($name === null) {
			return array_map(static fn(array $header) => $header[1], self::$headers);
		}
		return self::$headers[strtolower($name)][1] ?? null;
	}

	/**
	 * Clears every stored header.
	 */
	public static function reset(): void
	{
		self::$headers = [];
	}

	/**
	 * Sends the stored headers with header(), for requests that end before a response is built.
	 */
	public static function send(): void
	{
		if (headers_sent()) {
			return;
		}
		foreach (self::$headers as $key => [$name, $value]) {
			if ($key === 'status') {
				if ($value !== false) {
					http_response_code((int) $value);
				}
			} elseif ($value === false) {
				header_remove($name);
			} else {
				header($name . ': ' . $value);
			}
		}
	}

	/**
	 * Applies the stored headers and status to the response.
	 */
	public function onResponse(ResponseEvent $event): void
	{
		$response = $event->getResponse();
		foreach (self::$headers as $key => [$name, $value]) {
			if ($key === 'status') {
				if ($value !== false) {
					$response->setStatusCode((int) $value);
				}
			} elseif ($value === false) {
				$response->headers->remove($name);
			} else {
				$response->headers->set($name, $value);
			}
		}
	}
}

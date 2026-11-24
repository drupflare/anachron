<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Cache;

use Drupal\Core\Cache\CacheableResponseInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Puts the collected legacy cache metadata on the response, ahead of the page caches.
 */
final class LegacyCacheSubscriber implements EventSubscriberInterface
{
	public function __construct(private readonly LegacyCacheCollector $collector) {}

	/**
	 * Subscribes to the request, response and terminate events.
	 */
	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::REQUEST => ['onRequest', 1000],
			KernelEvents::RESPONSE => ['onResponse', 200],
			KernelEvents::TERMINATE => ['onTerminate', -1000],
		];
	}

	/**
	 * Starts a request with nothing collected.
	 */
	public function onRequest(RequestEvent $event): void
	{
		if ($event->isMainRequest()) {
			$this->collector->reset();
		}
	}

	/**
	 * Puts the collected metadata on the response.
	 */
	public function onResponse(ResponseEvent $event): void
	{
		$response = $event->getResponse();
		if ($response instanceof CacheableResponseInterface) {
			$response->addCacheableDependency($this->collector->metadata());
		}
	}

	/**
	 * Clears the collector after the response was sent.
	 */
	public function onTerminate(TerminateEvent $event): void
	{
		$this->collector->reset();
	}
}

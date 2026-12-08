<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\EventSubscriber;

use Drupal;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class HookInit implements EventSubscriberInterface
{
	public function __construct(private readonly ModuleHandlerInterface $moduleHandler) {}

	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::REQUEST => ['hookInit', 150],
		];
	}

	public function hookInit(RequestEvent $event): void
	{
		$_GET['q'] = $this->internalPath($event->getRequest()->getPathInfo());
		$this->moduleHandler->invokeAll('init');
	}

	/**
	 * Returns what Drupal 7 held in $_GET['q']: the internal path without a leading slash.
	 */
	private function internalPath(string $path): string
	{
		if ($path === '/') {
			$path = (string) Drupal::config('system.site')->get('page.front');
		}
		if (Drupal::hasService('path_alias.manager')) {
			$path = Drupal::service('path_alias.manager')->getPathByAlias($path);
		}
		return ltrim($path, '/');
	}
}

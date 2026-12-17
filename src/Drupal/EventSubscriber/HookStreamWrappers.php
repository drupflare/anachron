<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\EventSubscriber;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Registers the stream wrappers of Drupal 7's `hook_stream_wrappers()` on each request.
 *
 * Drupal 11 registers its wrappers from tagged services when the kernel boots, and PHP keeps a
 * registration only for the process. The hook runs here, so a wrapper is available from the first
 * request handler, as hook_init() is. A command line run does not pass through this event.
 *
 * A class is only checked when it is already loaded. Autoloading one can fail on a Drupal 7
 * interface anachron does not define, and that failure would stop every request.
 */
final class HookStreamWrappers implements EventSubscriberInterface
{
	public function __construct(
		private readonly ModuleHandlerInterface $moduleHandler,
		private readonly StreamWrapperManagerInterface $streamWrappers,
	) {}

	public static function getSubscribedEvents(): array
	{
		return [KernelEvents::REQUEST => ['registerWrappers', 160]];
	}

	public function registerWrappers(): void
	{
		$wrappers = [];
		$this->moduleHandler->invokeAllWith('stream_wrappers', static function (
			callable $listener,
		) use (&$wrappers): void {
			$wrappers = array_merge($wrappers, (array) $listener());
		});
		$this->moduleHandler->alter('stream_wrappers', $wrappers);
		foreach ($wrappers as $scheme => $info) {
			$class = $info['class'] ?? null;
			$type = $info['type'] ?? null;
			if (
				!is_string($scheme) ||
				!is_string($class) ||
				!is_int($type) ||
				!class_exists($class, false) ||
				!is_subclass_of($class, StreamWrapperInterface::class)
			) {
				CompatibilityRecord::note(
					'hook_stream_wrappers',
					CompatibilityRecord::REFUSED,
					"$scheme is skipped: its class is not loaded, or is not a Drupal 11 stream wrapper with a type",
				);
				continue;
			}
			if ($this->streamWrappers->getClass($scheme) !== false) {
				CompatibilityRecord::note(
					'hook_stream_wrappers',
					CompatibilityRecord::REFUSED,
					"$scheme is skipped: Drupal 11 already registers that scheme",
				);
				continue;
			}
			$this->streamWrappers->registerWrapper($scheme, $class, $type);
		}
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Cache;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheFactoryInterface;
use Drupal\Core\Cache\MemoryCache\MemoryCache;

/**
 * Builds one in-memory cache per bin and hands each the time service Drupal 11.4 requires.
 *
 * A contributed module that declared its own factory with `new MemoryCache()` fails on that core,
 * whose `MemoryBackend` constructor has a required time argument.
 */
final class MemoryCacheFactory implements CacheFactoryInterface
{
	/**
	 * Instantiated bins, by name.
	 *
	 * @var array<string, MemoryCache>
	 */
	private array $bins = [];

	public function __construct(private readonly TimeInterface $time) {}

	/**
	 * Returns the bin of a name, creating it on first use.
	 */
	public function get($bin): CacheBackendInterface
	{
		return $this->bins[$bin] ??= new MemoryCache($this->time);
	}
}

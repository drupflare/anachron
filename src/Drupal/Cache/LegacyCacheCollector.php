<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Cache;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * Collects the cache metadata of everything legacy code reads during a request.
 *
 * Drupal 7 modules have no cache tags, so a page they build would carry none. The shims for the
 * cache, variable, entity and database APIs write here, and the response takes the result. Tags
 * only narrow invalidation: a read that cannot be tagged adds the broad tag or max-age 0, and
 * contexts are only ever added.
 */
final class LegacyCacheCollector
{
	public const BROAD = 'legacy:all';

	public const TEMPORARY = 'legacy:cache:temporary';

	/**
	 * The tags read so far, as keys.
	 *
	 * @var array<string, true>
	 */
	private array $tags = [];

	/**
	 * The lowest max-age any access asked for.
	 */
	private int $maxAge = Cache::PERMANENT;

	/**
	 * The value kept for this request.
	 *
	 * @var array<string, true>
	 */
	private array $contexts = [];

	/**
	 * The collector of the running request, or null before the container exists.
	 */
	public static function current(): ?self
	{
		if (!\Drupal::hasContainer() || !\Drupal::getContainer()->has(self::class)) {
			return null;
		}
		$collector = \Drupal::getContainer()->get(self::class);
		return $collector instanceof self ? $collector : null;
	}

	/**
	 * Makes a string safe for a header and bounded in length, which tags travel in.
	 */
	public static function tag(string $prefix, string $name): string
	{
		$safe = preg_replace('/[^A-Za-z0-9_:.\-]/', '_', $name) ?? '';
		return $prefix . (strlen($safe) > 100 ? substr($safe, 0, 60) . '.' . md5($name) : $safe);
	}

	/**
	 * Adds the tags of something legacy code read.
	 *
	 * @param list<string> $tags
	 *   The tags.
	 */
	public function read(array $tags): void
	{
		foreach ($tags as $tag) {
			$this->tags[$tag] = true;
		}
	}

	/**
	 * Adds cache contexts the output depends on.
	 */
	public function context(string ...$contexts): void
	{
		foreach ($contexts as $context) {
			$this->contexts[$context] = true;
		}
	}

	/**
	 * Adds the broad tag, for an access that cannot be tagged.
	 */
	public function broad(string $reason): void
	{
		$this->tags[self::BROAD] = true;
		CompatibilityRecord::note(
			'cache tags',
			CompatibilityRecord::CHANGED,
			"legacy:all, $reason",
		);
	}

	/**
	 * Makes the response uncacheable, for an access that cannot be tagged.
	 */
	public function noCache(string $reason): void
	{
		$this->maxAge = 0;
		CompatibilityRecord::note('cache tags', CompatibilityRecord::REFUSED, "max-age 0, $reason");
	}

	/**
	 * Invalidates tags a legacy write affects, and the broad tag with them.
	 *
	 * @param list<string> $tags
	 *   The tags.
	 */
	public function invalidate(array $tags): void
	{
		Cache::invalidateTags([...$tags, self::BROAD]);
	}

	/**
	 * Returns what was collected as cache metadata.
	 */
	public function metadata(): CacheableMetadata
	{
		return (new CacheableMetadata())
			->setCacheTags(array_keys($this->tags))
			->setCacheContexts(array_keys($this->contexts))
			->setCacheMaxAge($this->maxAge);
	}

	/**
	 * Forgets what was collected.
	 */
	public function reset(): void
	{
		$this->tags = [];
		$this->contexts = [];
		$this->maxAge = Cache::PERMANENT;
	}
}

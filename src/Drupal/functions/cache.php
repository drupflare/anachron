<?php

declare(strict_types=1);

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheCollector;
use Drupflare\Anachron\Php\PhaseTrace;

const CACHE_PERMANENT = CacheBackendInterface::CACHE_PERMANENT;

// Drupal 7's value was -1, which is Drupal 11's permanent; cache_set() turns this one into a tag
const CACHE_TEMPORARY = CacheBackendInterface::CACHE_PERMANENT - 1;

/**
 * The Drupal 11 backend for a Drupal 7 bin name.
 *
 * Drupal 7 named bins after their table (`cache_bootstrap`, `cache_features`) and Drupal 11 names
 * the service without the prefix, adding it for the table. A bin with no service, such as one a
 * contrib module declared in its schema, gets a database backend over the same table.
 */
function _cache_get_object($bin)
{
	$bin = (string) $bin;
	$name =
		$bin === 'cache' ? 'default' : (str_starts_with($bin, 'cache_') ? substr($bin, 6) : $bin);
	$container = \Drupal::getContainer();
	foreach ([$name, $bin] as $candidate) {
		if ($container->has("cache.$candidate")) {
			return \Drupal::cache($candidate);
		}
	}
	return $container->get('cache.backend.database')->get($name);
}

function cache_get($cid, $bin = 'default')
{
	if ($bin === 'cache') {
		$bin = 'default';
	}
	PhaseTrace::call('cache_get ' . $bin . ' ' . substr((string) $cid, 0, 80));
	LegacyCacheCollector::current()?->read(_legacy_cache_tags($bin, [$cid]));
	return _cache_get_object($bin)->get($cid);
}

function cache_get_multiple(array &$cids, $bin = 'default')
{
	if ($bin === 'cache') {
		$bin = 'default';
	}
	LegacyCacheCollector::current()?->read(_legacy_cache_tags($bin, $cids));
	return _cache_get_object($bin)->getMultiple($cids);
}

function cache_set($cid, $data, $bin = 'default', $expire = CACHE_PERMANENT)
{
	if ($bin === 'cache') {
		$bin = 'default';
	}
	$tags = [];
	if ($expire === CACHE_TEMPORARY) {
		$expire = CACHE_PERMANENT;
		$tags = [LegacyCacheCollector::TEMPORARY];
	}
	PhaseTrace::note("begin cache_set $bin " . substr((string) $cid, 0, 80));
	_cache_get_object($bin)->set($cid, $data, $expire, $tags);
	PhaseTrace::note("end cache_set $bin " . substr((string) $cid, 0, 80));
	LegacyCacheCollector::current()?->invalidate(_legacy_cache_tags($bin, [$cid]));
}

function cache_clear_all($cid = null, $bin = null, $wildcard = false)
{
	if ($bin === 'cache') {
		$bin = 'default';
	}
	if (!isset($cid) && !isset($bin)) {
		try {
			_cache_get_object('render')->deleteAll();
			_cache_get_object('page')->deleteAll();
			_cache_get_object('dynamic_page_cache')->deleteAll();
		} catch (\Exception) {
		}
		Cache::invalidateTags([LegacyCacheCollector::TEMPORARY]);
		LegacyCacheCollector::current()?->invalidate([LegacyCacheCollector::BROAD]);
		return;
	}
	_cache_get_object($bin)->deleteAll();
	LegacyCacheCollector::current()?->invalidate(
		$cid !== null && $cid !== '*' && !$wildcard
			? _legacy_cache_tags($bin, [$cid])
			: [LegacyCacheCollector::tag('legacy:cache:', $bin)],
	);
}

/**
 * Tags for cache items of a bin: one for the bin, which a wildcard clear invalidates, one per item.
 *
 * @param array<mixed> $cids
 * @return list<string>
 */
function _legacy_cache_tags($bin, array $cids): array
{
	$bin = $bin === 'cache' ? 'default' : (string) $bin;
	$tags = [LegacyCacheCollector::tag('legacy:cache:', $bin)];
	foreach ($cids as $cid) {
		$tags[] = LegacyCacheCollector::tag("legacy:cache:$bin:", (string) $cid);
	}
	return $tags;
}

function cache_is_empty($bin)
{
	// @todo consequences of this?
	return false;
}

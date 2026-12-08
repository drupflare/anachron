<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Breadcrumb;

use Drupal\Core\Breadcrumb\Breadcrumb;
use Drupal\Core\Breadcrumb\BreadcrumbBuilderInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Link;
use Drupal\Core\Render\Markup;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Url;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;

/**
 * Applies the breadcrumb that drupal_set_breadcrumb() stored. Registered with the highest priority.
 */
final class LegacyBreadcrumbBuilder implements BreadcrumbBuilderInterface
{
	/**
	 * Applies when drupal_set_breadcrumb() stored a trail for this request.
	 */
	public function applies(
		RouteMatchInterface $route_match,
		?CacheableMetadata $cacheable_metadata = null,
	): bool {
		return LegacyPageState::breadcrumb() !== null;
	}

	/**
	 * Builds one link per stored trail item, keeping the path cache context.
	 */
	public function build(RouteMatchInterface $route_match): Breadcrumb
	{
		$breadcrumb = new Breadcrumb();
		$links = [];
		foreach (LegacyPageState::breadcrumb() ?? [] as $item) {
			$links[] = $this->link((string) $item);
		}
		$breadcrumb->setLinks($links);
		$breadcrumb->addCacheContexts(['url.path']);
		return $breadcrumb;
	}

	/**
	 * Converts one D7 trail item, an anchor or plain text, into a link.
	 */
	private function link(string $item): Link
	{
		if (preg_match('/^<a\s+href="([^"]*)"[^>]*>(.*)<\/a>$/s', $item, $matches) === 1) {
			$href = html_entity_decode($matches[1]);
			$url = str_starts_with($href, 'http')
				? Url::fromUri($href)
				: Url::fromUserInput('/' . ltrim($href, '/'));
			return Link::fromTextAndUrl(Markup::create($matches[2]), $url);
		}
		return Link::fromTextAndUrl(Markup::create($item), Url::fromRoute('<nolink>'));
	}
}

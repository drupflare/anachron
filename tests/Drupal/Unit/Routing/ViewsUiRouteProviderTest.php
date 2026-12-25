<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Routing;

use Drupflare\Anachron\Drupal\Controller\PageCallbackController;
use Drupflare\Anachron\Drupal\Routing\ViewsUiRouteProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class ViewsUiRouteProviderTest extends TestCase
{
	public function testADrupalSevenViewNameLeavesOnlyTheDrupalSevenRoute(): void
	{
		$routes = $this->prune('d7_page', []);

		self::assertNull($routes->get('entity.view.edit_display_form'));
		self::assertNotNull($routes->get('anachron_views_ui.edit'));
	}

	public function testAConfigViewNameLeavesOnlyTheCoreRoute(): void
	{
		$routes = $this->prune('frontpage', ['frontpage']);

		self::assertNotNull($routes->get('entity.view.edit_display_form'));
		self::assertNull($routes->get('anachron_views_ui.edit'));
	}

	public function testACorePageAtAStaticPathWinsOverDrupalSeven(): void
	{
		$candidates = new RouteCollection();
		$candidates->add('views_ui.add', new Route('/admin/structure/views/add'));
		$legacy = new Route('/admin/structure/views/add', ['_controller' => 'legacy']);
		$legacy->setOption('module', 'anachron_views_ui');
		$candidates->add('anachron_views_ui.add', $legacy);

		$routes = ViewsUiRouteProvider::prune(
			$candidates,
			'/admin/structure/views/add',
			static fn(string $name): bool => false,
		);

		self::assertNotNull($routes->get('views_ui.add'));
		self::assertNull($routes->get('anachron_views_ui.add'));
	}

	public function testAPathNoDrupalSevenRouteMatchesIsLeftAlone(): void
	{
		$routes = $this->prune('d7_page', [], '/admin/structure/views/view/d7_page/edit');

		self::assertNotNull($routes->get('entity.view.edit_display_form'));
		self::assertNotNull($routes->get('anachron_views_ui.edit'));
	}

	/**
	 * @param string[] $configViews
	 */
	private function prune(
		string $view,
		array $configViews,
		string $path = '/admin/structure/views/view/d7_page/edit/page_1',
	): RouteCollection {
		$candidates = new RouteCollection();
		$candidates->add('entity.view.edit_display_form', $this->coreRoute());
		$candidates->add('anachron_views_ui.edit', $this->drupalSevenRoute());
		return ViewsUiRouteProvider::prune(
			$candidates,
			str_replace('d7_page', $view, $path),
			static fn(string $name): bool => in_array($name, $configViews, true),
		);
	}

	private function coreRoute(): Route
	{
		$route = new Route('/admin/structure/views/view/{view}/edit/{display_id}', [
			'_controller' => 'ViewsUIController::edit',
			'display_id' => null,
		]);
		$route->setOption('parameters', ['view' => ['type' => 'entity:view']]);
		return $route;
	}

	private function drupalSevenRoute(): Route
	{
		$route = new Route('/admin/structure/views/view/{views_ui_cache}/edit/{arg6}', [
			'_controller' => PageCallbackController::class . '::getPage',
		]);
		$route->setOption('module', 'anachron_views_ui');
		return $route;
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Menu;

use Drupal\Core\Routing\RouteObjectInterface;
use Drupflare\Anachron\Drupal\Menu\LegacyMenu;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;
use PDO;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

final class LegacyMenuTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['retrofit_fixtures'];
	}

	protected function setUp(): void
	{
		parent::setUp();
		LegacyMenu::resetItems();
	}

	public function testAMatchedRouteWithoutARouterRowGivesAnItemWithAnEmptyCallback(): void
	{
		$this->visit('system/anachron-page');

		$item = menu_get_item();

		self::assertIsArray($item);
		self::assertSame('', $item['page_callback']);
		self::assertSame('system/anachron-page', $item['path']);
		self::assertTrue($item['access']);
		self::assertSame(['system', 'anachron-page'], $item['map']);
	}

	public function testARouterRowFromADriverThatReturnsStringsStillGivesAnItem(): void
	{
		menu_rebuild();
		LegacyMenu::resetItems();
		$client = $this->container->get('database')->getClientConnection();
		$client->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

		$item = menu_get_item('retrofit/drupal_set_title/extra');

		self::assertIsArray($item);
		self::assertSame(['extra'], $item['page_arguments']);
	}

	public function testAPathThatIsNotTheCurrentPageStillGivesFalse(): void
	{
		$this->visit('system/anachron-page');

		self::assertFalse(menu_get_item('system/other-page'));
	}

	public function testAPathWithNoAncestorInTheRouterGivesFalse(): void
	{
		$this->visit('system/anachron-page');
		variable_set('menu_masks', [6]);

		self::assertFalse(menu_get_item('system/other-page'));
	}

	public function testNoMatchedRouteGivesFalse(): void
	{
		$this->visit('system/anachron-page');
		$this->request()->attributes->remove(RouteObjectInterface::ROUTE_OBJECT);

		self::assertFalse(menu_get_item());
	}

	public function testRouterBuildMovesEachItemOutOfTheCallerArray(): void
	{
		$callbacks = [
			'node' => ['title' => 'Content', 'menu_name' => 'main-menu'],
			'node/add' => ['title' => 'Add', 'menu_name' => 'main-menu'],
		];

		[$menu] = LegacyMenu::routerBuild($callbacks);

		self::assertSame([], $callbacks);
		self::assertSame(['node', 'node/add'], array_keys($menu));
	}

	private function request(): Request
	{
		$request = $this->container->get('request_stack')->getCurrentRequest();
		assert($request instanceof Request);
		return $request;
	}

	private function visit(string $path): void
	{
		$attributes = $this->request()->attributes;
		$attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route("/$path"));
		$attributes->set(RouteObjectInterface::ROUTE_NAME, 'system.anachron_page');
		menu_set_active_item($path);
	}
}

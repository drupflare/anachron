<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Plugin;

use Drupal\Core\Cache\NullBackend;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupflare\Anachron\Drupal\Plugin\Derivative\MenuLinkDeriver;
use Drupflare\Anachron\Drupal\Routing\HookMenuRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\RouteCollection;

final class MenuLinkDeriverTest extends TestCase
{
	public function testAWildcardPathGetsNoMenuLink(): void
	{
		require_once __DIR__ . '/fixtures/wildcard_menu.php';
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler
			->method('invokeAllWith')
			->willReturnCallback(static function (string $hook, callable $callback): void {
				if ($hook === 'menu') {
					$callback('wildcard_menu_menu', 'wildcard_menu');
				}
			});
		$routes = $this->createStub(RouteProviderInterface::class);
		$routes->method('getRoutesByPattern')->willReturn(new RouteCollection());
		$deriver = new MenuLinkDeriver(
			new HookMenuRegistry($moduleHandler, new NullBackend('foo')),
			$routes,
		);

		$titles = array_column($deriver->getDerivativeDefinitions([]), 'title');

		self::assertSame(['Plain'], $titles);
	}
}

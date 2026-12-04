<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Routing;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Routing\RouteBuildEvent;
use Drupal\Core\State\StateInterface;
use Drupflare\Anachron\Drupal\Routing\HookAdminPaths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class HookAdminPathsMarkTest extends TestCase
{
	public function testAdminPathPatternsMarkMatchingRoutes(): void
	{
		$this->useModuleHandler(['admin/config/*' => true, 'node/*/edit' => true]);
		$routes = new RouteCollection();
		$routes->add('config', new Route('/admin/config/{name}'));
		$routes->add('edit', new Route('/node/{nid}/edit'));
		$routes->add('public', new Route('/user/{uid}'));

		$this->subject()->calculate(new RouteBuildEvent($routes));

		$this->assertTrue($routes->get('config')->getOption('_admin_route'));
		$this->assertTrue($routes->get('edit')->getOption('_admin_route'));
		$this->assertNull($routes->get('public')->getOption('_admin_route'));
	}

	public function testLaterPatternWinsOverAnEarlierOne(): void
	{
		$this->useModuleHandler(['admin/config/*' => true, 'admin/config/site' => false]);
		$routes = new RouteCollection();
		$routes->add('site', new Route('/admin/config/site'));
		$routes->add('other', new Route('/admin/config/other'));

		$this->subject()->calculate(new RouteBuildEvent($routes));

		$this->assertFalse($routes->get('site')->getOption('_admin_route'));
		$this->assertTrue($routes->get('other')->getOption('_admin_route'));
	}

	private function subject(): HookAdminPaths
	{
		return new HookAdminPaths($this->createMock(StateInterface::class));
	}

	/**
	 * @param array<string, bool> $paths
	 */
	private function useModuleHandler(array $paths): void
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->method('invokeAll')->with('admin_paths')->willReturn($paths);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with('module_handler')->willReturn($handler);
		\Drupal::setContainer($container);
	}
}

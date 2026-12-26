<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Menu;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\user\Entity\User;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class LegacyLocalTaskTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user'];

	protected static function getTestModules(): array
	{
		return ['wildcard_tabs_example'];
	}

	public function testATabTakesItsWildcardFromTheCurrentPathByPosition(): void
	{
		$this->installEntitySchema('user');
		User::create(['uid' => 1, 'name' => 'first'])->save();
		$this->container->get('router.builder')->rebuild();
		$route = $this->container
			->get('router.route_provider')
			->getRouteByName('entity.user.canonical');
		$request = Request::create('/user/1');
		$request->attributes->add([
			RouteObjectInterface::ROUTE_NAME => 'entity.user.canonical',
			RouteObjectInterface::ROUTE_OBJECT => $route,
			'_raw_variables' => new InputBag(['user' => '1']),
		]);
		$request->setSession(new Session(new MockArraySessionStorage()));
		$this->container->get('request_stack')->push($request);

		$cacheability = new CacheableMetadata();
		$build = $this->container
			->get('plugin.manager.menu.local_task')
			->getTasksBuild('entity.user.canonical', $cacheability);

		$urls = [];
		foreach ($build[0] as $tab) {
			$urls[(string) $tab['#link']['title']] = $tab['#link']['url']->toString();
		}
		self::assertSame('/user/1/things', $urls['Things'] ?? null);
		// no segment of the current path fills the second wildcard, so drupal 7 showed no tab
		self::assertArrayNotHasKey('One thing', $urls);
	}
}

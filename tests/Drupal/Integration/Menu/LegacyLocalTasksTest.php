<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Menu;

use Drupal\Core\Cache\CacheableMetadata;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class LegacyLocalTasksTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['local_tasks_example'];
	}

	public function testALegacyImplementationGetsTheRouterItemAndItsEditsReachTheTasks(): void
	{
		$data = [
			'tabs' => [
				0 => [
					'first' => ['#link' => ['title' => 'First']],
					'second' => ['#link' => ['title' => 'Second']],
				],
			],
		];
		$route = 'system.admin';
		$cacheability = new CacheableMetadata();
		$this->container
			->get('module_handler')
			->alter('menu_local_tasks', $data, $route, $cacheability);

		self::assertSame(['first'], array_keys($data['tabs'][0]));
		self::assertSame(
			['admin', 'admin'],
			$this->container->get('state')->get('local_tasks_example'),
		);
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Menu;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupflare\Anachron\Drupal\Menu\LegacyLocalTasksAlter;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\TestCase;

final class LegacyLocalTasksAlterTest extends TestCase
{
	protected function setUp(): void
	{
		CompatibilityRecord::reset();
	}

	/**
	 * @param array<string, callable> $hooks
	 */
	private function alter(array $hooks, array &$data): void
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler
			->method('invokeAllWith')
			->willReturnCallback(function (string $hook, callable $run) use ($hooks) {
				self::assertSame('menu_local_tasks_alter', $hook);
				foreach ($hooks as $module => $implementation) {
					$run($implementation, $module);
				}
			});
		$wrapper = new LegacyLocalTasksAlter($handler, fn(string $route) => 'admin/apps/%');
		$wrapper->run($data, 'apps.page', new CacheableMetadata());
	}

	private function data(): array
	{
		return [
			'tabs' => [
				0 => [
					'a' => ['#link' => ['title' => 'A'], '#weight' => 1],
					'b' => ['#link' => ['title' => 'B'], '#weight' => 2],
				],
			],
			'cacheability' => new CacheableMetadata(),
		];
	}

	public function testADrupal11ImplementationGetsTheRouteNameAndTheCacheability(): void
	{
		$seen = [];
		$hook = function (&$data, $route_name, $cacheability) use (&$seen) {
			$seen = [$route_name, $cacheability::class];
		};
		$data = $this->data();
		$this->alter(['core_module' => $hook], $data);
		self::assertSame(['apps.page', CacheableMetadata::class], $seen);
	}

	public function testADrupal7ImplementationGetsTheRouterItemAndTheRootPath(): void
	{
		$seen = [];
		$hook = function (&$data, $router_item, $root_path) use (&$seen) {
			$seen = [$router_item['path'], $root_path, $data['tabs'][0]['count']];
			$data['tabs'][0]['output'][0]['#weight'] = 9;
			$data['tabs'][0]['output'][1]['#link']['title'] = 'Renamed';
		};
		$data = $this->data();
		$this->alter(['legacy' => $hook], $data);
		self::assertSame(['admin/apps/%', 'admin/apps/%', 2], $seen);
		self::assertSame(9, $data['tabs'][0]['a']['#weight']);
		self::assertSame('Renamed', $data['tabs'][0]['b']['#link']['title']);
	}

	public function testATabTheLegacyImplementationRemovesIsRemoved(): void
	{
		$hook = function (&$data, $router_item, $root_path) {
			unset($data['tabs'][0]['output'][0]);
		};
		$data = $this->data();
		$this->alter(['legacy' => $hook], $data);
		self::assertSame(['b'], array_keys($data['tabs'][0]));
	}

	public function testALocalActionWithNoRouteIsNotKeptAndIsRecorded(): void
	{
		$hook = function (&$data, $router_item, $root_path) {
			$data['actions']['output'][] = [
				'#theme' => 'menu_local_action',
				'#link' => ['href' => ''],
			];
		};
		$data = $this->data();
		$this->alter(['media' => $hook], $data);
		self::assertSame([], LegacyLocalTasksAlter::actionsForRoute('apps.page'));
		self::assertArrayNotHasKey('actions', $data);
		$entry = CompatibilityRecord::all()[0];
		self::assertSame(CompatibilityRecord::REFUSED, $entry['outcome']);
		self::assertStringContainsString("media added a link for ''", $entry['detail']);
	}

	public function testActionsAreKeptPerRouteAndAnotherRouteGetsNone(): void
	{
		$hook = function (&$data, $router_item, $root_path) {
			$data['actions']['output'][] = [
				'#theme' => 'menu_local_action',
				'#link' => ['href' => ''],
			];
		};
		$this->alter(['media' => $hook], $this->data());
		self::assertSame([], LegacyLocalTasksAlter::actionsForRoute('some.other.route'));
	}

	public function testATabWithNoRouteIsDeniedAndRecorded(): void
	{
		$hook = function (&$data, $router_item, $root_path) {
			$data['tabs'][0]['output'][] = [
				'#link' => ['title' => 'X', 'href' => ''],
			];
		};
		$data = $this->data();
		$this->alter(['ctools' => $hook], $data);
		self::assertSame(['a', 'b'], array_keys($data['tabs'][0]));
		self::assertSame(CompatibilityRecord::REFUSED, CompatibilityRecord::all()[0]['outcome']);
	}

	public function testClassifiesByTheSecondParameter(): void
	{
		self::assertTrue(
			LegacyLocalTasksAlter::isLegacy(function (&$data, $router_item, $root_path) {}),
		);
		self::assertFalse(
			LegacyLocalTasksAlter::isLegacy(function (&$data, $route_name, $cacheability) {}),
		);
		self::assertFalse(
			LegacyLocalTasksAlter::isLegacy(function (&$data, string $anything, $c) {}),
		);
	}
}

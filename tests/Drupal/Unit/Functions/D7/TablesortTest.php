<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class TablesortTest extends TestCase
{
	/**
	 * @var array<string, mixed>
	 */
	private array $server = [];

	private ?Request $request = null;

	protected function setUp(): void
	{
		$this->server = $_SERVER;
		$this->container([]);
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		unset($GLOBALS['theme'], $GLOBALS['theme_key']);
	}

	protected function tearDown(): void
	{
		$_SERVER = $this->server;
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		drupal_page_is_cacheable(true);
		unset(
			$GLOBALS['timers'],
			$_GET['order'],
			$_GET['sort'],
			$_GET['q'],
			$_GET['page'],
			$_POST['form_build_id'],
		);
		Drupal::unsetContainer();
		parent::tearDown();
	}

	private function request(
		array $query = [],
		array $post = [],
		array $cookies = [],
		array $server = [],
	): void {
		$this->request = new Request(
			$query,
			$post,
			[],
			$cookies,
			[],
			$server + ['REQUEST_METHOD' => 'GET'],
		);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$this->request ??= Request::create('/');
		$requestStack = new RequestStack();
		$requestStack->push($this->request);
		$services += [
			'request_stack' => $requestStack,
			'state' => new class {
				public function get($name, $default = null)
				{
					return $default;
				}
			},
			'config.factory' => new class {
				public function get($name)
				{
					return new class {
						public function get($key)
						{
							return null;
						}
					};
				}
			},
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id] ?? null);
		Drupal::setContainer($container);
	}

	public function testTablesortInitReadsSortFromTheRequest(): void
	{
		$this->request(['order' => 'Name', 'sort' => 'desc']);
		$this->container([]);
		$ts = tablesort_init([
			['data' => 'Name', 'field' => 'name'],
			['data' => 'Date', 'field' => 'date'],
		]);
		self::assertSame('Name', $ts['name']);
		self::assertSame('name', $ts['sql']);
		self::assertSame('desc', $ts['sort']);
	}

	public function testTablesortHeaderLeavesPlainCellsAlone(): void
	{
		self::assertSame(
			'Plain',
			tablesort_header('Plain', [], ['name' => 'x', 'sort' => 'asc', 'query' => []]),
		);
	}

	public function testTablesortCellMarksTheSortedColumn(): void
	{
		$header = [['data' => 'Name', 'field' => 'name']];
		$ts = ['name' => 'Name', 'sort' => 'asc', 'query' => []];
		self::assertSame(
			['data' => 'x', 'class' => ['active']],
			tablesort_cell('x', $header, $ts, 0),
		);
	}

	public function testTablesortGetQueryParametersDropsSortParameters(): void
	{
		$this->request(['q' => 'node', 'sort' => 'asc', 'order' => 'Name', 'page' => '2']);
		$this->container([]);
		self::assertSame(['page' => '2'], tablesort_get_query_parameters());
	}
}

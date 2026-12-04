<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class PagerTest extends TestCase
{
	private ?Request $request = null;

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

	public function testPagerFindPageReadsOneElementOfTheCommaList(): void
	{
		$this->request(['page' => '3,7']);
		$this->container([]);
		self::assertSame(3, pager_find_page());
		self::assertSame(7, pager_find_page(1));
		self::assertSame(0, pager_find_page(2));
	}
}

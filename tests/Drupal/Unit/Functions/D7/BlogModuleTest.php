<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\user\UserInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class BlogModuleTest extends TestCase
{
	private ?Request $request = null;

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

	private function account(
		int $uid,
		array $permissions = [],
		bool $anonymous = false,
		bool $active = true,
	): UserInterface {
		$account = $this->createMock(UserInterface::class);
		$account->method('id')->willReturn($uid);
		$account->method('isAnonymous')->willReturn($anonymous);
		$account->method('isActive')->willReturn($active);
		$account
			->method('hasPermission')
			->willReturnCallback(fn($p) => in_array($p, $permissions, true));
		return $account;
	}

	public function testBlogPageUserAccessNeedsContentAccess(): void
	{
		$this->container(['current_user' => $this->account(5)]);
		self::assertFalse(blog_page_user_access($this->account(9, ['create blog content'])));

		$this->container(['current_user' => $this->account(5, ['access content'])]);
		self::assertTrue(blog_page_user_access($this->account(9, ['create blog content'])));
	}
}

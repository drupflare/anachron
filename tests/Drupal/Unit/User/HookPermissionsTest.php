<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\User;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\user\PermissionHandlerInterface;
use Drupflare\Anachron\Drupal\User\HookPermissions;
use PHPUnit\Framework\TestCase;

final class HookPermissionsTest extends TestCase
{
	public function testAHookThatReturnsNullAddsNoPermissions(): void
	{
		$inner = $this->createMock(PermissionHandlerInterface::class);
		$inner->method('getPermissions')->willReturn(['access content' => ['title' => 'x']]);
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler
			->method('invokeAllWith')
			->willReturnCallback(function (string $hook, callable $callback): void {
				$callback(fn() => null, 'empty');
				$callback(fn() => ['edit content' => ['description' => 'edit']], 'filled');
			});

		$permissions = (new HookPermissions($inner, $moduleHandler))->getPermissions();

		$this->assertSame(['title' => 'x'], $permissions['access content']);
		$this->assertSame(
			['description' => 'edit', 'provider' => 'filled'],
			$permissions['edit content'],
		);
		$this->assertCount(2, $permissions);
	}
}

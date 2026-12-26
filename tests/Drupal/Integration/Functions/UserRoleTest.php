<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupal\user\RoleInterface;
use Drupflare\Anachron\Drupal\Entity\Role;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class UserRoleTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user'];

	protected function setUp(): void
	{
		parent::setUp();
		$this->installConfig(['user']);
		Role::create(['id' => 'alpha', 'label' => 'Gamma'])->save();
		Role::create(['id' => 'delta', 'label' => 'Beta'])->save();
	}

	public function testADrupalSevenRoleNumberLoadsTheRoleItBecame(): void
	{
		self::assertSame('anonymous', user_role_load(1)?->id());
		self::assertNull(user_role_load(3));

		\Drupal::state()->set('anachron.d7_role_ids', [3 => 'delta']);

		self::assertSame('delta', user_role_load(3)?->id());
		self::assertSame('alpha', user_role_load('alpha')?->id());
	}

	public function testLoadByNameMatchesLabel(): void
	{
		$role = user_role_load_by_name('Beta');
		self::assertInstanceOf(RoleInterface::class, $role);
		self::assertSame('delta', $role->id());
	}

	public function testLoadByNameDoesNotMatchMachineId(): void
	{
		self::assertFalse(user_role_load_by_name('alpha'));
	}

	public function testLoadByNameMissingReturnsFalse(): void
	{
		self::assertFalse(user_role_load_by_name('Omega'));
	}
}

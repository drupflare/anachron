<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupal\user\Entity\Role;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class RoleGrantTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system', 'user'];

	public function testAGrantMadeDuringInstallBeforeThePermissionExistsIsKept(): void
	{
		// what core reads to tell that the installer is running
		$GLOBALS['install_state'] = [];
		Role::create(['id' => 'editor', 'label' => 'Editor'])->save();

		user_role_grant_permissions('editor', ['permission of a later module']);

		self::assertTrue(Role::load('editor')->hasPermission('permission of a later module'));
		unset($GLOBALS['install_state']);
	}
}

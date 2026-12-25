<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupal\user\Entity\User;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class UserDeleteMultipleTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user'];

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installSchema('user', ['users_data']);
		$this->installConfig(['user']);
	}

	public function testDeletingAUserWhoseSessionsTableIsMissingDeletesTheUser(): void
	{
		$account = User::create(['name' => 'gamma', 'status' => 1]);
		$account->save();
		$uid = (int) $account->id();

		user_delete_multiple([$uid]);

		self::assertNull(User::load($uid));
	}
}

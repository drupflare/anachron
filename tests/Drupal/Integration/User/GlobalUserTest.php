<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\User;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\Entity\User;
use Drupflare\Anachron\Drupal\User\GlobalUser;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class GlobalUserTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user'];

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
	}

	public function testAnAuthenticatedUserCarriesTheDrupalSevenProperties(): void
	{
		$account = User::create([
			'name' => 'ada',
			'mail' => 'ada@example.com',
			'timezone' => 'Europe/Paris',
			'preferred_langcode' => 'fr',
			'status' => 1,
			'init' => 'first@example.com',
		]);
		$account->save();
		$user = new GlobalUser($account);

		self::assertSame((int) $account->id(), $user->uid);
		self::assertSame('ada', $user->name);
		self::assertSame('ada@example.com', $user->mail);
		self::assertSame('Europe/Paris', $user->timezone);
		self::assertSame('fr', $user->language);
		self::assertSame(1, $user->status);
		self::assertSame('first@example.com', $user->init);
		self::assertIsInt($user->created);
		self::assertSame([], $user->data);
	}

	public function testIssetOnAProtectedCorePropertyDoesNotThrow(): void
	{
		$user = new GlobalUser(User::create(['name' => 'ada', 'timezone' => 'UTC']));

		self::assertTrue(isset($user->timezone));
		self::assertFalse(isset($user->no_such_property));
	}

	public function testTheAnonymousUserHasUidZeroAndNoMail(): void
	{
		$user = new GlobalUser(new AnonymousUserSession());

		self::assertSame(0, $user->uid);
		self::assertSame(0, $user->status);
		self::assertNull($user->mail);
		self::assertNull($user->timezone);
		self::assertFalse(isset($user->timezone));
	}

	public function testAWrittenPropertyReadsBack(): void
	{
		$user = new GlobalUser(new AnonymousUserSession());
		$user->cache = 5;
		$user->theme = 'bartik';

		self::assertSame(5, $user->cache);
		self::assertSame('bartik', $user->theme);
		self::assertTrue(isset($user->cache));

		unset($user->cache);

		self::assertFalse(isset($user->cache));
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration;

use Drupflare\Anachron\Drupal\EventSubscriber\HookInit;
use Drupflare\Anachron\Drupal\Language\GlobalLanguageSetter;
use Drupflare\Anachron\Tests\Drupal\Utils\RequestTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelEvents;

final class HookInitTest extends IntegrationTestCase
{
	use RequestTrait;

	protected static $modules = ['system'];

	protected static function getTestModules(): array
	{
		return ['retrofit_fixtures'];
	}

	public function testHook(): void
	{
		self::assertEquals(0, $this->container->get('state')->get('retrofit_fixtures_init'));
		$this->doRequest(Request::create('/retrofit/drupal_set_title'));
		self::assertEquals(1, $this->container->get('state')->get('retrofit_fixtures_init'));
	}

	public function testHookInitRunsAfterTheLanguageGlobalsAreSet(): void
	{
		$init = HookInit::getSubscribedEvents()[KernelEvents::REQUEST][1];
		$language = GlobalLanguageSetter::getSubscribedEvents()[KernelEvents::REQUEST][1];

		self::assertLessThan($language, $init);
	}

	public function testTheInternalPathIsInGetQBeforeHookInitRuns(): void
	{
		unset($_GET['q']);
		$this->doRequest(Request::create('/retrofit/drupal_set_title'));
		self::assertSame('retrofit/drupal_set_title', $_GET['q']);
	}
}

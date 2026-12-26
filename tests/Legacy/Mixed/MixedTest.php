<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Legacy\Mixed;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupflare\Anachron\Tests\Legacy\LegacyTestCase;
use Drupflare\Anachron\Tests\Legacy\Support\FixtureModuleList;
use Symfony\Component\HttpFoundation\Request;

final class MixedTest extends LegacyTestCase
{
	use UserCreationTrait;

	public function register(ContainerBuilder $container): void
	{
		parent::register($container);
		FixtureModuleList::$eras = ['d7', 'd8', 'd9', 'd10', 'd11'];
	}

	public function testModulesFromDrupalSevenToElevenAnswerOnOneSite(): void
	{
		$this->enableLegacy(
			'legacy_d7_basic',
			'legacy_d8_basic',
			'legacy_d9_basic',
			'legacy_d10_api',
			'legacy_d11_plain',
		);
		$this->setUpCurrentUser([], ['administer legacy d8']);

		$open = $this->doRequest(Request::create('/legacy-d7/open'));
		self::assertStringContainsString('open page', (string) $open->getContent());

		$greet = $this->doRequest(Request::create('/legacy-d8/greet'));
		self::assertStringContainsString('Greeting from D8', (string) $greet->getContent());

		$size = $this->doRequest(Request::create('/legacy-d9/size/2048'));
		self::assertSame('2 KB', $size->getContent());

		$format = $this->doRequest(Request::create('/legacy-d10/format-size'));
		self::assertSame(['size' => '1 KB'], json_decode((string) $format->getContent(), true));

		$answer = $this->doRequest(Request::create('/legacy-d11/answer'));
		self::assertStringContainsString('Answer from D11', (string) $answer->getContent());
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration;

use Drupflare\Anachron\Drupal\Extension\LegacySystemInfoAlter;
use Drupflare\Anachron\Drupal\Language\GlobalLanguage;
use Drupflare\Anachron\Drupal\LegacyGlobals;

final class LegacyGlobalsTest extends IntegrationTestCase
{
	protected static $modules = ['system'];

	protected function setUp(): void
	{
		parent::setUp();
		unset(
			$GLOBALS['language'],
			$GLOBALS['language_content'],
			$GLOBALS['language_url'],
			$GLOBALS['base_path'],
			$GLOBALS['install_state'],
		);
	}

	protected function tearDown(): void
	{
		LegacyGlobals::dropFallbackLanguage();
		unset($GLOBALS['base_path'], $GLOBALS['install_state']);
		parent::tearDown();
	}

	public function testAJobWithNoRequestGetsTheGlobalsDrupalSevenCodeReads(): void
	{
		LegacyGlobals::ensure();

		self::assertSame('/', $GLOBALS['base_path']);
		self::assertNull($GLOBALS['install_state']);
		self::assertFalse(isset($GLOBALS['install_state']));
		self::assertInstanceOf(GlobalLanguage::class, $GLOBALS['language']);
		self::assertInstanceOf(GlobalLanguage::class, $GLOBALS['language_content']);
		self::assertSame('en', $GLOBALS['language']->language);
	}

	public function testTheBasePathIsSetAloneWhenNoRequestSetIt(): void
	{
		LegacyGlobals::ensureBasePath();
		self::assertSame('/', $GLOBALS['base_path']);
		self::assertFalse(array_key_exists('install_state', $GLOBALS));

		$GLOBALS['base_path'] = '/site/';
		LegacyGlobals::ensureBasePath();
		self::assertSame('/site/', $GLOBALS['base_path']);
	}

	public function testBuildingSystemInfoSetsTheBasePathForAFileUrl(): void
	{
		$info = [];
		LegacySystemInfoAlter::run(
			\Drupal::moduleHandler(),
			$info,
			\Drupal::service('extension.list.module')->get('system'),
			'module',
		);

		self::assertSame('/', $GLOBALS['base_path']);
	}

	public function testAGlobalThatIsAlreadySetIsKept(): void
	{
		$GLOBALS['base_path'] = '/site/';
		$GLOBALS['install_state'] = ['parameters' => []];

		LegacyGlobals::ensure();

		self::assertSame('/site/', $GLOBALS['base_path']);
		self::assertSame(['parameters' => []], $GLOBALS['install_state']);
	}

	public function testTheFallbackLanguageIsDroppedSoTheRequestCanNegotiateItsOwn(): void
	{
		LegacyGlobals::ensure();
		LegacyGlobals::dropFallbackLanguage();

		self::assertArrayNotHasKey('language', $GLOBALS);

		$GLOBALS['language'] = 'negotiated';
		LegacyGlobals::dropFallbackLanguage();

		self::assertSame('negotiated', $GLOBALS['language']);
	}
}

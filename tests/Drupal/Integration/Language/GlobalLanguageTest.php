<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Language;

use Drupal\Core\Language\Language;
use Drupflare\Anachron\Drupal\Language\GlobalLanguage;
use Drupflare\Anachron\Tests\Drupal\Utils\RequestTrait;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;
use Symfony\Component\HttpFoundation\Request;

final class GlobalLanguageTest extends IntegrationTestCase
{
	use RequestTrait;

	public function testGlobalLanguage(): void
	{
		$this->doRequest(Request::create('/'));
		$this->assertArrayHasKey('language', $GLOBALS);
		self::assertEquals('en', $GLOBALS['language']->language);
		$this->assertArrayHasKey('language_content', $GLOBALS);
		self::assertEquals('en', $GLOBALS['language_content']->language);
		$this->assertArrayHasKey('language_url', $GLOBALS);
		self::assertEquals('en', $GLOBALS['language_url']->language);
	}

	public function testAPropertyCanBePassedByReferenceWithoutANotice(): void
	{
		$language = new GlobalLanguage(new Language(['id' => 'fr']));
		$notices = [];
		set_error_handler(static function (int $number, string $message) use (&$notices): bool {
			$notices[] = $message;
			return true;
		});
		try {
			$seen = self::readByReference($language->language);
		} finally {
			restore_error_handler();
		}

		self::assertSame([], $notices);
		self::assertSame('fr', $seen);
	}

	private static function readByReference(mixed &$value): mixed
	{
		return $value;
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class LanguageListTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'language'];

	protected function setUp(): void
	{
		parent::setUp();
		$this->installConfig(['language']);
		ConfigurableLanguage::createFromLangcode('es')->save();
		$this->config('language.negotiation')
			->set('url.prefixes.es', 'es')
			->set('url.domains.es', 'es.example.com')
			->save();
	}

	public function testALanguageCarriesItsNativeNamePrefixAndDomain(): void
	{
		$spanish = language_list()['es'];

		self::assertSame('es', $spanish->language);
		self::assertSame('Español', $spanish->native);
		self::assertSame('es', $spanish->prefix);
		self::assertSame('es.example.com', $spanish->domain);
	}

	public function testALanguageWithNoNegotiationSettingHasEmptyStrings(): void
	{
		$english = language_list()['en'];

		self::assertSame('', $english->prefix);
		self::assertSame('', $english->domain);
	}
}

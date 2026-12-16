<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupflare\Anachron\Drupal\Database\LanguagesTable;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class LanguagesTableTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system', 'user', 'language'];

	protected function setUp(): void
	{
		parent::setUp();
		LanguagesTable::forget();
		$this->installConfig(['language']);
		ConfigurableLanguage::createFromLangcode('es')->save();
		$this->config('language.negotiation')->set('url.prefixes.es', 'es')->save();
	}

	public function testALanguageReadsWithItsNameNativeNameAndPrefix(): void
	{
		$row = db_select('languages')
			->fields('languages')
			->condition('language', 'es')
			->execute()
			->fetchObject();

		self::assertSame('Spanish', $row->name);
		self::assertSame('Español', $row->native);
		self::assertSame('es', $row->prefix);
		self::assertSame(1, (int) $row->enabled);
	}

	public function testARawQueryReadsEveryLanguage(): void
	{
		$codes = db_query('SELECT language FROM {languages} ORDER BY language')->fetchCol();

		self::assertSame(['en', 'es'], $codes);
	}

	public function testAChangeToALanguageReachesTheNextRead(): void
	{
		ConfigurableLanguage::load('es')->set('label', 'Castilian')->save();
		self::assertSame(
			'Castilian',
			db_query('SELECT name FROM {languages} WHERE language = :code', [
				':code' => 'es',
			])->fetchField(),
		);

		ConfigurableLanguage::load('es')->disable()->save();
		self::assertSame(
			0,
			(int) db_query('SELECT enabled FROM {languages} WHERE language = :code', [
				':code' => 'es',
			])->fetchField(),
		);
	}

	public function testADeletedLanguageLeavesTheTable(): void
	{
		ConfigurableLanguage::load('es')->delete();

		self::assertSame(['en'], db_query('SELECT language FROM {languages}')->fetchCol());
	}
}

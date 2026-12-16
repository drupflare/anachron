<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class LocaleTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system', 'user', 'language', 'locale'];

	protected function setUp(): void
	{
		parent::setUp();
		$this->installConfig(['language']);
		$this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location']);
		ConfigurableLanguage::createFromLangcode('es')->save();

		$storage = \Drupal::service('locale.storage');
		$this->addTranslation($storage, 'Hello', '', 'Hola');
		$this->addTranslation($storage, 'Post', 'verb', 'Publicar');
	}

	private function addTranslation(
		object $storage,
		string $source,
		string $context,
		string $translation,
	): void {
		$string = $storage->createString([
			'source' => $source,
			'context' => $context,
			'location' => '',
			'version' => 'none',
		]);
		$string->save();
		$storage
			->createTranslation([
				'lid' => $string->lid,
				'language' => 'es',
				'translation' => $translation,
			])
			->save();
	}

	public function testAFoundStringReturnsItsTranslation(): void
	{
		self::assertSame('Hola', locale('Hello', null, 'es'));
	}

	public function testAContextSelectsItsOwnTranslation(): void
	{
		self::assertSame('Publicar', locale('Post', 'verb', 'es'));
		self::assertSame('Post', locale('Post', null, 'es'));
	}

	public function testAMissingStringReturnsItself(): void
	{
		self::assertSame('Missing text', locale('Missing text', null, 'es'));
	}

	public function testANullStringReturnsAnEmptyListAndRecordsARefusal(): void
	{
		CompatibilityRecord::reset();

		self::assertSame([], locale());

		$records = CompatibilityRecord::all();
		self::assertCount(1, $records);
		self::assertSame('locale()', $records[0]['shim']);
		self::assertSame(CompatibilityRecord::REFUSED, $records[0]['outcome']);
	}

	public function testALanguageNameIsTheEnabledLanguageName(): void
	{
		self::assertSame('Spanish', locale_language_name('es'));
	}

	public function testAnEmptyOrUnknownCodeIsAll(): void
	{
		self::assertSame('All', locale_language_name(''));
		self::assertSame('All', locale_language_name('xx'));
	}
}

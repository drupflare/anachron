<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Translation;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Language\LanguageDefault;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupflare\Anachron\Drupal\Translation\LegacyPlaceholders;
use Drupflare\Anachron\Drupal\Translation\LegacyTranslationManager;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../src/Drupal/functions/bootstrap.php';

final class LegacyPlaceholdersTest extends TestCase
{
	protected function setUp(): void
	{
		CompatibilityRecord::reset();
		LegacyPlaceholders::forget();
	}

	public function testABangPlaceholderIsInsertedWithoutEscaping(): void
	{
		$markup = $this->translate('Required by: !list, @name', [
			'!list' => '<b>a</b>',
			'@name' => '<i>',
		]);

		self::assertSame('Required by: <b>a</b>, &lt;i&gt;', (string) $markup);
	}

	public function testAValueIsNotSubstitutedASecondTime(): void
	{
		$markup = $this->translate('!a @b', ['!a' => '@b', '@b' => 'Z']);

		self::assertSame('@b Z', (string) $markup);
	}

	public function testALongerNameWinsOverItsPrefix(): void
	{
		$markup = $this->translate('!module and !module-list', [
			'!module' => 'm',
			'!module-list' => 'l',
		]);

		self::assertSame('m and l', (string) $markup);
	}

	public function testAStringWithoutBangKeysIsLeftAlone(): void
	{
		$markup = $this->translate('Hello @name', ['@name' => 'x']);

		self::assertSame('Hello x', (string) $markup);
		self::assertSame([], CompatibilityRecord::all());
	}

	public function testANonScalarValueBecomesEmpty(): void
	{
		$markup = $this->translate('a!x', ['!x' => ['array']]);

		self::assertSame('a', (string) $markup);
	}

	public function testTheRewriteIsRecordedOnce(): void
	{
		$this->translate('!a', ['!a' => '1'])->render();
		$this->translate('!b', ['!b' => '2'])->render();

		self::assertCount(
			1,
			array_filter(
				CompatibilityRecord::all(),
				static fn(array $entry): bool => $entry['shim'] === 'placeholder !',
			),
		);
	}

	public function testFormatStringInsertsABangValueRaw(): void
	{
		self::assertSame(
			'<u>x</u> &amp;',
			(string) format_string('!a @b', [
				'!a' => '<u>x</u>',
				'@b' => '&',
			]),
		);
	}

	public function testWatchdogPutsABangValueIntoTheMessage(): void
	{
		$logged = [];
		$channel = $this->createMock(LoggerChannelInterface::class);
		$channel
			->method('log')
			->willReturnCallback(function ($level, $message, array $context) use (&$logged): void {
				$logged = [$message, $context];
			});
		$factory = $this->createMock(LoggerChannelFactoryInterface::class);
		$factory->method('get')->willReturn($channel);
		$container = new ContainerBuilder();
		$container->set('logger.factory', $factory);
		\Drupal::setContainer($container);

		watchdog('x', 'Saved !name as @type', ['!name' => '<b>n</b>', '@type' => 't']);

		self::assertSame('Saved <b>n</b> as @type', $logged[0]);
		self::assertSame(['@type' => 't', 'link' => ''], $logged[1]);
	}

	public function testANullValuePrintsAsNothing(): void
	{
		$markup = $this->translate('a@x b%y c!z', ['@x' => null, '%y' => null, '!z' => null]);

		self::assertSame('a b<em class="placeholder"></em> c', (string) $markup);
		self::assertSame('d ', (string) format_string('d @x', ['@x' => null]));
	}

	public function testHasLooksForBangKeysAndNullValues(): void
	{
		self::assertTrue(LegacyPlaceholders::has(['!a' => 1]));
		self::assertTrue(LegacyPlaceholders::has(['@a' => null]));
		self::assertFalse(LegacyPlaceholders::has(['@a' => '!x', 0 => '!y']));
	}

	/**
	 * @param array<string, mixed> $args
	 */
	private function translate(string $string, array $args): TranslatableMarkup
	{
		$manager = new LegacyTranslationManager(new LanguageDefault(['id' => 'en']));
		// phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
		return new TranslatableMarkup($string, $args, [], $manager);
	}
}

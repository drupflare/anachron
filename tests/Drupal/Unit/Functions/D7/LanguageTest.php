<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class LanguageTest extends TestCase
{
	protected function tearDown(): void
	{
		\Drupal::unsetContainer();
	}

	public function testNegotiationGetAnyReadsInterfaceMethods(): void
	{
		$config = $this->createMock(ImmutableConfig::class);
		$config
			->method('get')
			->with('negotiation.language_interface.enabled')
			->willReturn(['language-url' => true]);
		$factory = $this->createMock(ConfigFactoryInterface::class);
		$factory->method('get')->with('language.types')->willReturn($config);
		$this->useServices(['config.factory' => $factory]);

		$this->assertTrue(language_negotiation_get_any('locale-url'));
		$this->assertFalse(language_negotiation_get_any('locale-user'));
	}

	public function testNegotiationSetOrdersProvidersByWeight(): void
	{
		$saved = [];
		$editable = $this->createMock(Config::class);
		$editable
			->method('set')
			->willReturnCallback(function ($key, $value) use (&$saved, $editable) {
				$saved[$key] = $value;
				return $editable;
			});
		$factory = $this->createMock(ConfigFactoryInterface::class);
		$factory->method('getEditable')->with('language.types')->willReturn($editable);
		$this->useServices(['config.factory' => $factory]);

		language_negotiation_set('language', ['locale-user' => 2, 'locale-url' => ['weight' => 1]]);
		$this->assertSame(
			['language-url' => true, 'language-user' => true],
			$saved['negotiation.language_interface.enabled'],
		);
		$this->assertSame(
			['language-url' => 1, 'language-user' => 2],
			$saved['negotiation.language_interface.method_weights'],
		);
	}

	public function testLanguageUrlSplitPrefixFindsMatchingLanguage(): void
	{
		$de = (object) ['language' => 'de', 'prefix' => 'de'];
		[$language, $path] = language_url_split_prefix('de/node/1', [$de]);
		$this->assertSame($de, $language);
		$this->assertSame('node/1', $path);
		$this->assertSame([false, 'fr/node'], language_url_split_prefix('fr/node', [$de]));
	}

	/**
	 * Registers the given services in a fake container.
	 *
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}
}

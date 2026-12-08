<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class HelpersTest extends TestCase
{
	public function testFilterKeywordsBecomeOffsets(): void
	{
		$this->assertSame(0, _image_d7_filter_keyword('left', 200, 50));
		$this->assertSame(150, _image_d7_filter_keyword('right', 200, 50));
		$this->assertSame(50, _image_d7_filter_keyword('center', 200, 100));
		$this->assertSame('12', _image_d7_filter_keyword('12', 200, 50));
	}

	public function testFilterPluginMappingKeepsCoreFiltersAndWrapsOthers(): void
	{
		self::assertSame(
			['plugin' => 'filter_html', 'instance' => 'filter_html', 'legacy' => false],
			_legacy_filter_plugin('filter_html'),
		);
		self::assertSame(
			['plugin' => 'legacy_filter', 'instance' => 'legacy_my_filter', 'legacy' => true],
			_legacy_filter_plugin('my_filter'),
		);
	}

	public function testLanguageObjectCarriesD7Defaults(): void
	{
		$language = new class {
			public function id(): string
			{
				return 'fr';
			}

			public function label(): string
			{
				return 'French';
			}

			public function getDirection(): string
			{
				return 'ltr';
			}

			public function status(): bool
			{
				return true;
			}

			public function getWeight(): int
			{
				return 2;
			}
		};

		$config = new Config(
			'language.negotiation',
			$this->createStub(StorageInterface::class),
			$this->createStub(EventDispatcherInterface::class),
			$this->createStub(TypedConfigManagerInterface::class),
		);
		$config->initWithData(['url' => ['prefixes' => ['fr' => 'fr']]]);
		$factory = $this->createStub(ConfigFactoryInterface::class);
		$factory->method('get')->willReturn($config);
		$container = new ContainerBuilder();
		$container->set('config.factory', $factory);
		Drupal::setContainer($container);

		try {
			$object = _legacy_language_object($language);
		} finally {
			Drupal::unsetContainer();
		}

		self::assertSame('fr', $object->language);
		self::assertSame('fr', $object->prefix);
		self::assertSame('', $object->domain);
		self::assertSame('Français', $object->native);
		self::assertSame(0, $object->direction);
		self::assertSame(1, $object->enabled);
		self::assertSame(2, $object->weight);
		self::assertSame('', $object->formula);
	}

	public function testLanguageIndexGroupsByEnabledFlag(): void
	{
		$en = (object) ['language' => 'en', 'enabled' => 1, 'weight' => 0];
		$fr = (object) ['language' => 'fr', 'enabled' => 0, 'weight' => 1];

		$byStatus = _legacy_language_index([$en, $fr], 'enabled');

		self::assertSame(['en'], array_keys($byStatus[1]));
		self::assertSame(['fr'], array_keys($byStatus[0]));
	}

	public function testPathPropertiesUseAliasEntityFields(): void
	{
		self::assertSame(
			['id' => 3, 'path' => '/node/1', 'langcode' => 'en'],
			_legacy_path_properties(['pid' => 3, 'source' => 'node/1', 'language' => 'en']),
		);
	}

	public function testPathArrayStripsLeadingSlashes(): void
	{
		$entity = new class {
			public function getPath(): string
			{
				return '/node/1';
			}

			public function getAlias(): string
			{
				return '/about';
			}

			public function id(): int
			{
				return 5;
			}

			public function language(): object
			{
				return new class {
					public function getId(): string
					{
						return 'en';
					}
				};
			}
		};

		self::assertSame(
			['source' => 'node/1', 'alias' => 'about', 'pid' => 5, 'language' => 'en'],
			_legacy_path_array($entity),
		);
	}
}

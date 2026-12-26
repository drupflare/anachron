<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

require_once __DIR__ . '/../../../../../src/Drupal/constants/file.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/ranked.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/form.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/variable.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/theme.php';

use Drupal;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class TranslationModuleTest extends TestCase
{
	/**
	 * @var array<string, mixed>
	 */
	private array $server = [];

	private ?Request $request = null;

	protected function setUp(): void
	{
		$this->server = $_SERVER;
		$this->container([]);
	}

	protected function tearDown(): void
	{
		$_SERVER = $this->server;
		drupal_save_session(true);
		LegacyPageState::reset();
		unset(
			$GLOBALS['timers'],
			$_GET['order'],
			$_GET['sort'],
			$_GET['q'],
			$_GET['page'],
			$_POST['form_build_id'],
		);

		\Drupal::unsetContainer();
		parent::tearDown();
	}

	public function testTranslationSupportedTypeIsOffByDefault(): void
	{
		self::assertFalse(translation_supported_type('article'));
	}

	public function testTranslationNodeGetTranslationsIsNullForAnInvalidId(): void
	{
		$this->assertNull(translation_node_get_translations('abc'));
	}

	public function testTranslationNodeGetTranslationsKeepsViewableTranslations(): void
	{
		$translation = $this->createMock(NodeInterface::class);
		$translation->method('access')->willReturn(true);
		$translation->method('id')->willReturn(4);
		$translation->method('bundle')->willReturn('article');
		$translation->method('getOwnerId')->willReturn(1);
		$translation->method('isPublished')->willReturn(true);
		$translation->method('label')->willReturn('Bonjour');
		$language = new class {
			public function getId(): string
			{
				return 'fr';
			}
		};
		$node = $this->createMock(NodeInterface::class);
		$node->method('getTranslationLanguages')->willReturn([$language]);
		$node->method('getTranslation')->with('fr')->willReturn($translation);
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->with(3)->willReturn($node);
		$this->useServices(['entity_type.manager' => $this->entityTypeManager($storage)]);

		$translations = translation_node_get_translations(3);

		$this->assertEquals(
			(object) [
				'nid' => 4,
				'type' => 'article',
				'uid' => 1,
				'status' => 1,
				'title' => 'Bonjour',
				'language' => 'fr',
			],
			$translations['fr'],
		);
	}

	public function testTranslationPathsAreEmptyForAPathThatIsNotANode(): void
	{
		$this->assertSame([], translation_path_get_translations('user/1'));
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	private function entityTypeManager(EntityStorageInterface $storage): EntityTypeManagerInterface
	{
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('getStorage')->willReturn($storage);
		return $manager;
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$services['cache.memory'] ??= $this->createStub(
			\Drupal\Core\Cache\CacheBackendInterface::class,
		);
		$this->request ??= Request::create('/');
		$requestStack = new RequestStack();
		$requestStack->push($this->request);
		$services += [
			'request_stack' => $requestStack,
			'state' => new class {
				public function get($name, $default = null)
				{
					return $default;
				}
			},
			'config.factory' => new class {
				public function get($name)
				{
					return new class {
						public function get($key)
						{
							return null;
						}
					};
				}
			},
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id] ?? null);
		Drupal::setContainer($container);
	}
}

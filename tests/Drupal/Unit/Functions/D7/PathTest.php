<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Path\PathMatcherInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\filter\Entity\FilterFormat;
use Drupflare\Anachron\Drupal\Entity\Role;
use Drupflare\Anachron\Drupal\Http\LegacyResponseHeaders;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;

require_once __DIR__ . '/../../../../../src/Drupal/constants/bootstrap.php';
// The unit bootstrap does not map the filter module's namespace.
require_once __DIR__ .
	'/../../../../../vendor/drupal/core/modules/filter/src/FilterFormatInterface.php';
require_once __DIR__ .
	'/../../../../../vendor/drupal/core/modules/filter/src/Entity/FilterFormat.php';
// Global functions, because hooks are called by name.
require_once __DIR__ . '/fixtures/hooks.php';

final class PathTest extends TestCase
{
	protected function setUp(): void
	{
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		unset($GLOBALS['theme'], $GLOBALS['theme_key']);
	}

	protected function tearDown(): void
	{
		LegacyResponseHeaders::reset();
		LegacyPageState::reset();
		drupal_save_session(true);
		drupal_page_is_cacheable(true);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		Drupal::setContainer($container);
	}

	public function testDrupalGetPathAliasReturnsAliasWithoutSlash(): void
	{
		$aliases = new class {
			public function getAliasByPath(string $path, ?string $langcode = null): string
			{
				return $path === '/node/1' ? '/about' : $path;
			}
		};
		$this->useServices(['path_alias.manager' => $aliases]);

		$this->assertSame('about', drupal_get_path_alias('node/1'));
		$this->assertSame('node/2', drupal_get_path_alias('node/2'));
	}

	public function testDrupalGetNormalPathResolvesAnAliasToItsInternalPath(): void
	{
		$aliases = new class {
			public function getPathByAlias(string $alias, ?string $langcode = null): string
			{
				return $alias === '/about' ? '/node/5' : $alias;
			}
		};
		$this->useServices([
			'path_alias.manager' => $aliases,
			'module_handler' => $this->alterRecorder(),
			'theme.manager' => $this->alterRecorder(),
		]);

		$this->assertSame('node/5', drupal_get_normal_path('about'));
	}

	public function testDrupalIsFrontPageAndMatchPathDelegateToPathMatcher(): void
	{
		$matcher = $this->createMock(PathMatcherInterface::class);
		$matcher->method('isFrontPage')->willReturn(true);
		$matcher
			->expects($this->once())
			->method('matchPath')
			->with('node/1', 'node/*')
			->willReturn(true);
		$this->useServices(['path.matcher' => $matcher]);

		$this->assertTrue(drupal_is_front_page());
		$this->assertTrue(drupal_match_path('node/1', 'node/*'));
	}

	public function testDrupalValidPathAcceptsFrontAndExternalPathsWithoutTheValidator(): void
	{
		$this->assertTrue(drupal_valid_path('<front>'));
		$this->assertTrue(drupal_valid_path('http://example.com/x'));
	}

	public function testDrupalValidPathAsksThePathValidator(): void
	{
		$validator = $this->createMock(PathValidatorInterface::class);
		$validator->method('isValid')->willReturnMap([['node/1', true], ['node/none', false]]);
		$this->useServices(['path.validator' => $validator]);

		$this->assertTrue(drupal_valid_path('node/1'));
		$this->assertFalse(drupal_valid_path('node/none'));
	}

	public function testPathSaveCreatesAliasWithLeadingSlashes(): void
	{
		$entity = $this->createMock(EntityInterface::class);
		$entity->method('id')->willReturn(5);
		$entity->expects($this->once())->method('save');
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage
			->expects($this->once())
			->method('create')
			->with(['path' => '/node/1', 'alias' => '/about', 'langcode' => 'en'])
			->willReturn($entity);
		$this->container([
			'entity_type.manager' => $this->entityTypeManager([
				'path_alias' => $storage,
			]),
		]);

		$path = ['source' => 'node/1', 'alias' => 'about', 'language' => 'en'];
		path_save($path);

		self::assertSame(5, $path['pid']);
	}

	private function alterRecorder(): object
	{
		return new class {
			public function alter(mixed ...$args): void {}

			public function hasActiveTheme(): bool
			{
				return true;
			}
		};
	}

	public function testCacheSystemPathsRecordsARefusalAndWritesNothing(): void
	{
		CompatibilityRecord::reset();
		drupal_cache_system_paths();
		$entries = CompatibilityRecord::all();
		$this->assertSame('drupal_cache_system_paths()', $entries[0]['shim']);
		$this->assertSame(CompatibilityRecord::REFUSED, $entries[0]['outcome']);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository->method('getEntityTypeFromClass')->willReturnCallback(
			fn(string $class) => match ($class) {
				Role::class => 'user_role',
				FilterFormat::class => 'filter_format',
				default => 'user',
			},
		);
		$moduleHandler = $this->createMock(ModuleHandlerInterface::class);
		$moduleHandler->method('getModuleList')->willReturn([]);
		$services += [
			'entity_type.repository' => $repository,
			'module_handler' => $moduleHandler,
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	private function entityTypeManager(array $storages): EntityTypeManagerInterface
	{
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('hasDefinition')->willReturn(true);
		$manager->method('getStorage')->willReturnCallback(fn($type) => $storages[$type]);
		return $manager;
	}
}

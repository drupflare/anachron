<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

require_once dirname(__DIR__, 5) . '/src/Drupal/functions/field.php';

require_once dirname(__DIR__, 5) . '/vendor/drupal/core/modules/comment/src/CommentInterface.php';
require_once dirname(__DIR__, 3) . '/Utils/search-index-interface.php';

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\search\SearchIndexInterface;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class SearchModuleTest extends TestCase
{
	private const ENTITY_TYPES = [
		FieldConfig::class => 'field_config',
		FieldStorageConfig::class => 'field_storage_config',
		EntityViewDisplay::class => 'entity_view_display',
		NodeType::class => 'node_type',
		Node::class => 'node',
		Vocabulary::class => 'taxonomy_vocabulary',
	];

	public static function setUpBeforeClass(): void
	{
		require_once dirname(__DIR__, 5) . '/vendor/drupal/core/includes/common.inc';
	}

	protected function setUp(): void
	{
		CompatibilityRecord::reset();
	}

	public function testSearchGetInfoListsThePluginsAndTheActiveOnes(): void
	{
		$plugins = $this->createMock(PluginManagerInterface::class);
		$plugins->method('getDefinitions')->willReturn([
			'node_search' => ['label' => 'Content', 'provider' => 'node'],
		]);
		$state = $this->createMock(StateInterface::class);
		$state
			->method('get')
			->willReturnCallback(
				static fn(string $name, mixed $default = null): mixed => $name ===
				'search_active_modules'
					? ['node_search']
					: $default,
			);
		$this->wire(
			[],
			[
				'plugin.manager.search' => $plugins,
				'module_handler' => $this->createMock(ModuleHandlerInterface::class),
				'state' => $state,
			],
		);

		$this->assertSame(
			['node_search' => ['title' => 'Content', 'path' => 'node_search', 'module' => 'node']],
			search_get_info(true),
		);
		$this->assertSame(['node_search'], array_keys(search_get_info()));
	}

	public function testSearchGetInfoNamesAPluginThatDeclaresNoLabelOrProvider(): void
	{
		$plugins = $this->createMock(PluginManagerInterface::class);
		$plugins->method('getDefinitions')->willReturn(['bare_search' => []]);
		$this->wire(
			[],
			[
				'plugin.manager.search' => $plugins,
				'module_handler' => $this->createMock(ModuleHandlerInterface::class),
			],
		);

		$this->assertSame(
			[
				'bare_search' => [
					'title' => 'bare_search',
					'path' => 'bare_search',
					'module' => 'bare_search',
				],
			],
			search_get_info(true),
		);
	}

	public function testSearchHelpAnswersTheSettingsPage(): void
	{
		$this->useServices([]);
		$this->assertStringContainsString(
			'search engine maintains',
			search_help('admin/config/search/settings', ''),
		);
		$this->assertSame('', search_help('node/1', ''));
	}

	public function testSearchMenuAccessNeedsTheSearchPermission(): void
	{
		$account = $this->createMock(AccountInterface::class);
		$account
			->method('hasPermission')
			->willReturnCallback(
				static fn(string $permission): bool => $permission === 'search content',
			);
		$this->useServices(['current_user' => $account]);

		$this->assertTrue(_search_menu_access('anachron_tail_no_search_module'));

		$denied = $this->createMock(AccountInterface::class);
		$denied->method('hasPermission')->willReturn(false);
		$this->useServices(['current_user' => $denied]);
		$this->assertFalse(_search_menu_access('anachron_tail_no_search_module'));
	}

	public function testSearchExpressionInsertReplacesAnOption(): void
	{
		$this->assertSame(
			'cat type:page',
			search_expression_insert('cat type:article', 'type', 'page'),
		);
		$this->assertSame('cat', search_expression_insert('cat type:article', 'type'));
	}

	public function testSearchIndexIndexesTheTextInTheCurrentLanguage(): void
	{
		$language = $this->createMock(LanguageInterface::class);
		$language->method('getId')->willReturn('en');
		$languages = $this->createMock(LanguageManagerInterface::class);
		$languages->method('getCurrentLanguage')->willReturn($language);
		$index = $this->createMock(SearchIndexInterface::class);
		$index->expects($this->once())->method('index')->with('node_search', 5, 'en', 'some text');
		$this->useServices(['language_manager' => $languages, 'search.index' => $index]);

		search_index(5, 'node', 'some text');
	}

	public function testSearchReindexClearsTheSameTypeSearchIndexWrote(): void
	{
		$index = $this->createMock(SearchIndexInterface::class);
		$index->expects($this->once())->method('clear')->with('node_search', 5);
		$this->useServices(['search.index' => $index]);

		search_reindex(5, 'node');
	}

	public function testAnachronSearchTypeMapsNodeToItsDrupalElevenTypeAndKeepsOtherTypes(): void
	{
		$this->assertSame('node_search', anachron_search_type('node'));
		$this->assertSame('user', anachron_search_type('user'));
	}

	public function testSearchIndexWithoutSearchModuleRecordsARefusal(): void
	{
		$this->useServices([]);

		search_index(5, 'node', 'some text');

		$entries = CompatibilityRecord::all();
		$this->assertCount(1, $entries);
		$this->assertSame('search_index()', $entries[0]['shim']);
		$this->assertSame(CompatibilityRecord::REFUSED, $entries[0]['outcome']);
	}

	public function testFullSearchReindexWithoutSearchModuleStillRunsTheResetHooks(): void
	{
		$modules = $this->createMock(ModuleHandlerInterface::class);
		$modules
			->expects($this->once())
			->method('invokeAll')
			->with('search_reset', [])
			->willReturn([]);
		$this->useServices(['module_handler' => $modules]);

		search_reindex();

		$entries = CompatibilityRecord::all();
		$this->assertCount(1, $entries);
		$this->assertSame('search_reindex()', $entries[0]['shim']);
		$this->assertSame(CompatibilityRecord::REFUSED, $entries[0]['outcome']);
	}

	public function testPartialSearchReindexWithoutSearchModuleRecordsARefusal(): void
	{
		$this->useServices([]);

		search_reindex(5, 'node');

		$entries = CompatibilityRecord::all();
		$this->assertCount(1, $entries);
		$this->assertSame('search_reindex()', $entries[0]['shim']);
		$this->assertSame(CompatibilityRecord::REFUSED, $entries[0]['outcome']);
	}

	/**
	 * @param array<string, object> $storages
	 * @param array<string, object> $services
	 * @param array<string, EntityTypeInterface> $definitions
	 */
	private function wire(
		array $storages = [],
		array $services = [],
		array $definitions = [],
	): EntityTypeManagerInterface&MockObject {
		$types = $this->createMock(EntityTypeManagerInterface::class);
		$types
			->method('getStorage')
			->willReturnCallback(
				fn(string $id): EntityStorageInterface => $storages[$id] ??
					$this->createMock(EntityStorageInterface::class),
			);
		$types
			->method('getDefinition')
			->willReturnCallback(fn(string $id) => $definitions[$id] ?? null);
		$types
			->method('hasDefinition')
			->willReturnCallback(fn(string $id) => isset($definitions[$id]));
		$types->method('getDefinitions')->willReturn($definitions);
		$repository = $this->createMock(EntityTypeRepositoryInterface::class);
		$repository
			->method('getEntityTypeFromClass')
			->willReturnCallback(fn(string $class) => self::ENTITY_TYPES[$class]);
		$services += [
			'entity_field.manager' => $this->createMock(EntityFieldManagerInterface::class),
			'entity_type.bundle.info' => $this->createMock(EntityTypeBundleInfoInterface::class),
		];
		$container = new Container();
		$container->set('entity_type.manager', $types);
		$container->set('entity_type.repository', $repository);
		foreach ($services as $id => $service) {
			$container->set($id, $service);
		}
		\Drupal::setContainer($container);
		return $types;
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$services['string_translation'] ??= $this->translation();
		$container = $this->createMock(ContainerInterface::class);
		$container
			->method('has')
			->willReturnCallback(static fn(string $id): bool => array_key_exists($id, $services));
		$container
			->method('get')
			->willReturnCallback(static fn(string $id): object => $services[$id]);
		\Drupal::setContainer($container);
	}

	private function translation(): TranslationInterface
	{
		$translation = $this->createMock(TranslationInterface::class);
		$translation
			->method('translateString')
			->willReturnCallback(
				static fn(TranslatableMarkup $markup): string => $markup->getUntranslatedString(),
			);
		return $translation;
	}
}

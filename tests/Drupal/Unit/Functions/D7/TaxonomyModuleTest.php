<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

require_once dirname(__DIR__, 5) . '/src/Drupal/functions/field.php';

require_once dirname(__DIR__, 5) . '/vendor/drupal/core/modules/comment/src/CommentInterface.php';
require_once dirname(__DIR__, 3) . '/Utils/search-index-interface.php';

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Entity\EntityViewBuilder;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\TermInterface;
use Drupal\taxonomy\TermStorageInterface;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupflare\Anachron\Drupal\Entity\WrappedContentEntity;
use Drupflare\Anachron\Php\CompatibilityRecord;
use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class TaxonomyModuleTest extends TestCase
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

	public function testTaxonomyTermLoadMultipleByIdsAndConditions(): void
	{
		$termA = $this->createMock(TermInterface::class);
		$termB = $this->createMock(TermInterface::class);
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage
			->method('loadMultiple')
			->with([1, 2])
			->willReturn([1 => $termA, 2 => $termB]);
		$storage
			->method('loadByProperties')
			->with(['vid' => 'tags'])
			->willReturn([1 => $termA, 2 => $termB]);
		$this->wire(['taxonomy_term' => $storage]);

		$loaded = taxonomy_term_load_multiple([1, 2]);
		$this->assertSame([1, 2], array_keys($loaded));
		$this->assertInstanceOf(LegacyEntity::class, $loaded[1]);
		$this->assertSame($termA, $loaded[1]->getEntity());
		$filtered = taxonomy_term_load_multiple([1, 3], ['vid' => 'tags']);
		$this->assertSame([1], array_keys($filtered));
		$this->assertSame($termA, $filtered[1]->getEntity());
	}

	public function testTaxonomyVocabularyMachineNameLoadReturnsTheDrupal7Shape(): void
	{
		$vocabulary = $this->vocabulary('tags', 4, 'Tags');
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->willReturnMap([['tags', $vocabulary], ['missing', null]]);
		$storage->method('loadMultiple')->willReturn([$vocabulary]);
		$this->wire(['taxonomy_vocabulary' => $storage]);

		$loaded = taxonomy_vocabulary_machine_name_load('tags');
		if (!is_object($loaded)) {
			$this->fail('The vocabulary was not loaded.');
		}
		$this->assertSame(4, $loaded->vid);
		$this->assertSame('Tags', $loaded->name);
		$this->assertSame('tags', $loaded->machine_name);
		$this->assertFalse(taxonomy_vocabulary_machine_name_load('missing'));
	}

	public function testTaxonomyVocabularyMachineNameLoadAcceptsANullNameAsNoVocabulary(): void
	{
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->expects($this->never())->method('load');
		$this->wire(['taxonomy_vocabulary' => $storage]);

		$this->assertFalse(taxonomy_vocabulary_machine_name_load(null));
	}

	public function testTaxonomyVocabularyLoadMultipleFiltersByVidAndColumn(): void
	{
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage
			->method('loadMultiple')
			->willReturn([
				$this->vocabulary('tags', 4, 'Tags'),
				$this->vocabulary('pages', 5, 'Pages'),
			]);
		$this->wire(['taxonomy_vocabulary' => $storage]);

		$this->assertSame([5], array_keys(taxonomy_vocabulary_load_multiple([5])));
		$this->assertSame(
			[4],
			array_keys(taxonomy_vocabulary_load_multiple([], ['machine_name' => 'tags'])),
		);
		$loaded = taxonomy_vocabulary_load(5);
		if (!is_object($loaded)) {
			$this->fail('The vocabulary was not loaded.');
		}
		$this->assertSame(5, $loaded->vid);
		$this->assertFalse(taxonomy_vocabulary_load(9));
		$this->assertSame(['tags', 'pages'], array_keys(taxonomy_vocabulary_get_names()));
	}

	public function testTaxonomyVocabularyLoadMultipleRefusesAnUnknownColumn(): void
	{
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('loadMultiple')->willReturn([]);
		$this->wire(['taxonomy_vocabulary' => $storage]);

		$this->expectException(InvalidArgumentException::class);
		taxonomy_vocabulary_load_multiple([], ['colour' => 'red']);
	}

	public function testTaxonomyVocabularySaveInsertsANewVocabularyWithTheNextVid(): void
	{
		$created = $this->vocabulary('tags', null, 'Tags');
		$existing = $this->vocabulary('pages', 4, 'Pages');
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('create')->willReturn($created);
		$storage->method('loadMultiple')->willReturn([$existing]);
		$this->wire(['taxonomy_vocabulary' => $storage]);

		$vocabulary = (object) ['name' => ' Tags ', 'machine_name' => 'tags'];
		$this->assertSame(SAVED_NEW, taxonomy_vocabulary_save($vocabulary));
		$this->assertSame(5, $vocabulary->vid);
		$this->assertSame('taxonomy', $vocabulary->module);
	}

	public function testTaxonomyVocabularyDeleteRemovesItsTermsAndTheVocabulary(): void
	{
		$vocabulary = $this->vocabulary('tags', 4, 'Tags');
		$vocabulary->expects($this->once())->method('delete');
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('loadMultiple')->willReturn([$vocabulary]);
		$term = $this->createMock(TermInterface::class);
		$terms = $this->createMock(EntityStorageInterface::class);
		$terms
			->method('loadByProperties')
			->with(['vid' => 'tags'])
			->willReturn([$term]);
		$terms
			->expects($this->once())
			->method('delete')
			->with([$term]);
		$fields = $this->createMock(EntityStorageInterface::class);
		$fields->method('loadMultiple')->willReturn([]);
		$state = $this->createMock(StateInterface::class);
		$state
			->expects($this->once())
			->method('delete')
			->with('field_bundle_settings_taxonomy_term__tags');
		$this->wire(
			[
				'taxonomy_vocabulary' => $storage,
				'taxonomy_term' => $terms,
				'field_config' => $fields,
			],
			['state' => $state, 'module_handler' => $this->moduleHandler()],
		);

		$result = taxonomy_vocabulary_delete(4);

		$this->assertSame(SAVED_DELETED, $result);
	}

	public function testTaxonomyTermSaveUpdatesTheTermAndReplacesItsParents(): void
	{
		$term = $this->createMock(TermInterface::class);
		$term->method('id')->willReturn(6);
		$term->method('bundle')->willReturn('tags');
		$term->method('isNew')->willReturn(false);
		$term
			->method('hasField')
			->willReturnCallback(static fn(string $name): bool => $name === 'parent');
		$sets = [];
		$term
			->method('set')
			->willReturnCallback(static function (string $name, mixed $value) use (&$sets): null {
				$sets[$name] = $value;
				return null;
			});
		$term->expects($this->once())->method('save');
		$terms = $this->createMock(EntityStorageInterface::class);
		$terms->method('load')->willReturnMap([[6, $term], [99, null]]);
		$this->wire(['taxonomy_term' => $terms]);

		$object = (object) ['tid' => 6, 'name' => 'Fiction', 'parent' => 3];
		$this->assertSame(SAVED_UPDATED, taxonomy_term_save($object));
		$this->assertSame([['target_id' => 3]], $sets['parent']);
		$this->assertSame('tags', $object->vocabulary_machine_name);
		$this->assertFalse(taxonomy_term_save((object) ['tid' => 99, 'name' => 'Lost']));
	}

	public function testTaxonomyGetParentsAllWrapsTheTermAndItsAncestors(): void
	{
		$term = $this->createMock(TermInterface::class);
		$parent = $this->createMock(TermInterface::class);
		$storage = $this->createMock(TermStorageInterface::class);
		$storage
			->method('loadAllParents')
			->with(5)
			->willReturn([5 => $term, 2 => $parent]);
		$this->wire(['taxonomy_term' => $storage]);

		$parents = taxonomy_get_parents_all(5);
		$this->assertCount(2, $parents);
		$this->assertInstanceOf(WrappedContentEntity::class, $parents[0]);
		$this->assertInstanceOf(WrappedContentEntity::class, $parents[1]);
	}

	public function testTaxonomyGetChildrenKeysByTermId(): void
	{
		$child = $this->createMock(TermInterface::class);
		$storage = $this->createMock(TermStorageInterface::class);
		$storage
			->method('loadChildren')
			->with(5)
			->willReturn([6 => $child]);
		$this->wire(['taxonomy_term' => $storage]);

		$children = taxonomy_get_children(5);
		$this->assertSame([6], array_keys($children));
		$this->assertInstanceOf(WrappedContentEntity::class, $children[6]);
		$this->assertSame([], taxonomy_get_children(0));
	}

	public function testTaxonomyGetChildrenFiltersByVocabulary(): void
	{
		$tag = $this->createMock(TermInterface::class);
		$tag->method('bundle')->willReturn('tags');
		$other = $this->createMock(TermInterface::class);
		$other->method('bundle')->willReturn('pages');
		$storage = $this->createMock(TermStorageInterface::class);
		$storage
			->method('loadChildren')
			->with(5)
			->willReturn([6 => $tag, 7 => $other]);
		$vocabularies = $this->createMock(EntityStorageInterface::class);
		$vocabularies->method('loadMultiple')->willReturn([$this->vocabulary('tags', 1, 'Tags')]);
		$this->wire(['taxonomy_term' => $storage, 'taxonomy_vocabulary' => $vocabularies]);

		$this->assertSame([6], array_keys(taxonomy_get_children(5, 1)));
	}

	public function testTaxonomyTermDeleteRemovesTheTermAndItsOnlyParentChildren(): void
	{
		$parent = $this->createMock(EntityInterface::class);
		$parent->expects($this->once())->method('delete');
		$child = $this->createMock(EntityInterface::class);
		$child->method('id')->willReturn(2);
		$child->expects($this->once())->method('delete');

		$storage = $this->createMock(TermStorageInterface::class);
		$storage
			->method('loadChildren')
			->willReturnCallback(static fn($tid): array => $tid === 1 ? [$child] : []);
		$storage->method('loadParents')->willReturn([$parent]);
		$storage
			->method('load')
			->willReturnCallback(static fn($tid) => $tid === 1 ? $parent : $child);
		$this->useServices([
			'entity_type.manager' => $this->entityTypes(['taxonomy_term' => $storage]),
		]);

		$this->assertSame(3, taxonomy_term_delete(1));
	}

	public function testTaxonomyTermUriUsesTheEntityId(): void
	{
		$term = $this->createMock(EntityInterface::class);
		$term->method('id')->willReturn('7');
		$this->assertSame(['path' => 'taxonomy/term/7'], taxonomy_term_uri($term));
	}

	public function testTaxonomyTermEditAccessNeedsTheVocabularyPermission(): void
	{
		$account = $this->createMock(AccountInterface::class);
		$account
			->method('hasPermission')
			->willReturnCallback(
				static fn(string $permission): bool => $permission === 'edit terms in tags',
			);
		$this->useServices(['current_user' => $account]);

		$tags = $this->createMock(EntityInterface::class);
		$tags->method('bundle')->willReturn('tags');
		$other = $this->createMock(EntityInterface::class);
		$other->method('bundle')->willReturn('other');

		$this->assertTrue(taxonomy_term_edit_access($tags));
		$this->assertFalse(taxonomy_term_edit_access($other));
	}

	public function testTaxonomyTermShowBuildsTheFullViewOfTheTerm(): void
	{
		$term = $this->createMock(EntityInterface::class);
		$builder = $this->createMock(EntityViewBuilder::class);
		$builder
			->expects($this->once())
			->method('view')
			->with($term, 'full')
			->willReturn(['#markup' => 'term']);
		$this->useServices([
			'entity_type.manager' => $this->entityTypes([], ['taxonomy_term' => $builder]),
		]);

		$this->assertSame(['#markup' => 'term'], taxonomy_term_show($term));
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
	 * A vocabulary mock that keeps its Drupal 7 vid as a third-party setting.
	 */
	private function vocabulary(string $machine, ?int $vid, string $label): Vocabulary&MockObject
	{
		$vocabulary = $this->createMock(Vocabulary::class);
		$vocabulary->method('id')->willReturn($machine);
		$vocabulary->method('label')->willReturn($label);
		$vocabulary->method('getDescription')->willReturn('');
		$vocabulary->method('get')->with('weight')->willReturn(0);
		$vocabulary
			->method('getThirdPartySetting')
			->willReturnCallback(
				static fn(string $module, string $key, mixed $default = null): mixed => $key ===
				'vid'
					? $vid
					: $default,
			);
		$vocabulary->method('setThirdPartySetting')->willReturnSelf();
		$vocabulary->method('save')->willReturn(2);
		return $vocabulary;
	}

	private function moduleHandler(): ModuleHandlerInterface
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->method('invokeAll')->willReturn([]);
		return $handler;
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

	/**
	 * @param array<string, object> $storages
	 * @param array<string, object> $builders
	 */
	private function entityTypes(
		array $storages = [],
		array $builders = [],
	): EntityTypeManagerInterface {
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager
			->method('getStorage')
			->willReturnCallback(static fn(string $type): object => $storages[$type]);
		$manager
			->method('getViewBuilder')
			->willReturnCallback(static fn(string $type): object => $builders[$type]);
		return $manager;
	}
}

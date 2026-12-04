<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

require_once dirname(__DIR__, 5) . '/src/Drupal/functions/field.php';

require_once dirname(__DIR__, 5) . '/vendor/drupal/core/modules/comment/src/CommentInterface.php';
require_once dirname(__DIR__, 5) .
	'/vendor/drupal/core/modules/search/src/SearchIndexInterface.php';

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\Schema;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class BookModuleTest extends TestCase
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

	public function testBookGetBooksIsEmptyWithoutABookTable(): void
	{
		$schema = $this->createMock(Schema::class);
		$schema->method('tableExists')->with('book')->willReturn(false);
		$database = $this->createMock(Connection::class);
		$database->method('schema')->willReturn($schema);
		$this->wire([], ['database' => $database]);

		$this->assertSame([], book_get_books());
	}

	public function testBookGetBooksIsEmptyWhenNoBookRowsExist(): void
	{
		$schema = $this->createMock(Schema::class);
		$schema->method('tableExists')->with('book')->willReturn(true);
		$result = $this->createMock(StatementInterface::class);
		$result->method('fetchCol')->willReturn([]);
		$select = $this->createMock(SelectInterface::class);
		$select->method('distinct')->willReturnSelf();
		$select->method('fields')->willReturnSelf();
		$select->method('execute')->willReturn($result);
		$database = $this->createMock(Connection::class);
		$database->method('schema')->willReturn($schema);
		$database->method('select')->willReturn($select);
		$this->wire([], ['database' => $database]);

		$this->assertSame([], book_get_books());
	}

	public function testBookGetBooksTagsTheQueryForNodeAccess(): void
	{
		$schema = $this->createMock(Schema::class);
		$schema->method('tableExists')->with('book')->willReturn(true);
		$ids = $this->createMock(StatementInterface::class);
		$ids->method('fetchCol')->willReturn([5]);
		$rows = new \ArrayIterator([(object) ['bid' => 5, 'nid' => 5, 'type' => 'book']]);
		$first = $this->createMock(SelectInterface::class);
		$first->method('distinct')->willReturnSelf();
		$first->method('fields')->willReturnSelf();
		$first->method('execute')->willReturn($ids);
		$second = $this->createMock(SelectInterface::class);
		$second->method('execute')->willReturn($rows);
		$second->expects($this->once())->method('addTag')->with('node_access');
		$database = $this->createMock(Connection::class);
		$database->method('schema')->willReturn($schema);
		$database->method('select')->willReturnOnConsecutiveCalls($first, $second);
		$this->wire([], ['database' => $database]);

		$this->assertSame([5 => ['bid' => 5, 'nid' => 5, 'type' => 'book']], book_get_books());
	}

	public function testBookChildrenOfALeafIsEmpty(): void
	{
		$this->assertSame('', book_children(['mlid' => 1, 'has_children' => false]));
	}

	public function testBookLinkLoadRecordsTheMissingTables(): void
	{
		$this->useServices(['database' => $this->database(false)]);

		$this->assertFalse(book_link_load(1));
		$this->assertContains('book_link_load()', array_column(CompatibilityRecord::all(), 'shim'));
	}

	public function testBookNodeDeleteIgnoresANonNodeAndRecordsTheMissingTables(): void
	{
		$this->useServices(['database' => $this->database(false)]);
		book_node_delete((object) []);
		$this->assertSame([], CompatibilityRecord::all());

		book_node_delete($this->createMock(NodeInterface::class));
		$this->assertContains(
			'book_node_delete()',
			array_column(CompatibilityRecord::all(), 'shim'),
		);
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

	private function database(bool $tableExists): Connection
	{
		$schema = $this->createMock(Schema::class);
		$schema->method('tableExists')->willReturn($tableExists);
		$database = $this->createMock(Connection::class);
		$database->method('schema')->willReturn($schema);
		return $database;
	}
}

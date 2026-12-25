<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

require_once dirname(__DIR__, 5) . '/src/Drupal/functions/field.php';

require_once dirname(__DIR__, 5) . '/vendor/drupal/core/modules/comment/src/CommentInterface.php';
require_once dirname(__DIR__, 3) . '/Utils/search-index-interface.php';

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Entity\EntityViewBuilder;
use Drupal\Core\Entity\EntityViewBuilderInterface;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\comment\CommentInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\EntityOwnerInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Entity\Query\QueryInterface;

final class CommentModuleTest extends TestCase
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

	public function testCommentSaveInsertsANewCommentOnTheCommentField(): void
	{
		$entity = $this->createMock(ContentEntityInterface::class);
		$entity->method('isNew')->willReturn(true);
		$entity->method('id')->willReturn(9);
		$entity
			->expects($this->once())
			->method('set')
			->with('comment_body', [
				'value' => 'Hi',
				'format' => 'plain_text',
			]);
		$entity->expects($this->once())->method('save');
		$comments = $this->createMock(EntityStorageInterface::class);
		$comments
			->expects($this->once())
			->method('create')
			->with([
				'entity_type' => 'node',
				'entity_id' => 5,
				'field_name' => 'comment',
				'comment_type' => 'comment',
			])
			->willReturn($entity);
		$this->wire(['comment' => $comments], ['current_user' => $this->noPermissions()]);
		$comment = (object) [
			'nid' => 5,
			'node_type' => 'comment_node_page',
			'comment' => 'Hi',
			'format' => 'plain_text',
		];

		$this->assertSame(SAVED_NEW, comment_save($comment));
		$this->assertSame(9, $comment->cid);
	}

	public function testCommentSaveUpdatesAnExistingComment(): void
	{
		$entity = $this->createMock(ContentEntityInterface::class);
		$entity->method('isNew')->willReturn(false);
		$entity->expects($this->once())->method('save');
		$comments = $this->createMock(EntityStorageInterface::class);
		$comments->method('load')->with(9)->willReturn($entity);
		$comments->expects($this->never())->method('create');
		$this->wire(['comment' => $comments], ['current_user' => $this->noPermissions()]);
		$comment = (object) [
			'cid' => 9,
			'nid' => 5,
			'node_type' => 'comment_node_page',
			'comment' => 'Edited',
		];

		$this->assertSame(SAVED_UPDATED, comment_save($comment));
	}

	public function testCommentLoadMultipleLoadsByIdAndResets(): void
	{
		$comment = $this->createMock(ContentEntityInterface::class);
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage
			->expects($this->once())
			->method('resetCache')
			->with([7]);
		$storage
			->method('loadMultiple')
			->with([7])
			->willReturn([7 => $comment]);
		$this->wire(['comment' => $storage]);

		$loaded = comment_load_multiple([7], [], true);
		$this->assertSame([7], array_keys($loaded));
		$this->assertSame($comment, $loaded[7]->getEntity());
	}

	public function testCommentViewMultipleSetsWeightsInOrder(): void
	{
		$first = $this->createMock(EntityInterface::class);
		$first->method('id')->willReturn(5);
		$second = $this->createMock(EntityInterface::class);
		$second->method('id')->willReturn(6);
		$builder = $this->createMock(EntityViewBuilderInterface::class);
		$builder
			->method('viewMultiple')
			->with([$first, $second], 'full', null)
			->willReturn([6 => ['#markup' => 'b'], 5 => ['#markup' => 'a']]);
		$types = $this->wire();
		$types->method('getViewBuilder')->with('comment')->willReturn($builder);

		$build = comment_view_multiple([$first, $second], null, 'full', 10);
		$this->assertSame(10, $build[5]['#weight']);
		$this->assertSame(11, $build[6]['#weight']);
		$this->assertSame([5, 6, '#sorted'], array_keys($build));
	}

	public function testCommentAccessGrantsEditOnlyToTheOwnerOrAnAdministrator(): void
	{
		$comment = $this->createMockForIntersectionOfInterfaces([
			EntityOwnerInterface::class,
			EntityPublishedInterface::class,
		]);
		$comment->method('getEntityTypeId')->willReturn('comment');
		$comment->method('getOwnerId')->willReturn(4);
		$comment->method('isPublished')->willReturn(true);
		$this->wire();

		$this->assertTrue(comment_access('edit', $comment, $this->account(true, true, 9)));
		$this->assertTrue(comment_access('edit', $comment, $this->account(false, true, 4)));
		$this->assertFalse(comment_access('edit', $comment, $this->account(false, true, 9)));
		$this->assertFalse(comment_access('edit', $comment, $this->account(false, false, 0)));
		$this->assertFalse(comment_access('delete', $comment, $this->account(true, true, 9)));
	}

	public function testCommentModesUseTheDrupalSevenConstants(): void
	{
		$this->useServices([]);

		$modes = _comment_get_modes();
		$this->assertSame([0, 1], array_keys($modes));
		$this->assertSame('Threaded list', (string) $modes[1]);
	}

	public function testCommentPerPageOffersNineChoices(): void
	{
		$choices = _comment_per_page();
		$this->assertSame([10, 30, 50, 70, 90, 150, 200, 250, 300], array_keys($choices));
	}

	public function testCommentPrepareThreadTracksDivsAndFirstNew(): void
	{
		$comments = [
			1 => (object) ['thread' => '01/', 'new' => 0],
			2 => (object) ['thread' => '01.00/', 'new' => 1],
			3 => (object) ['thread' => '02/', 'new' => 1],
		];
		comment_prepare_thread($comments);
		$this->assertTrue($comments[2]->first_new);
		$this->assertFalse(isset($comments[3]->first_new));
		$this->assertSame(1, $comments[2]->divs);
		$this->assertSame(-1, $comments[3]->divs);
		$this->assertSame(0, $comments[3]->divs_final);
	}

	public function testCommentNumNewIsFalseForAnonymousUsers(): void
	{
		$account = $this->createMock(AccountInterface::class);
		$account->method('id')->willReturn(0);
		$this->useServices(['current_user' => $account]);

		$this->assertFalse(comment_num_new(5));
	}

	public function testCommentViewKeepsTheDrupalSevenAnchor(): void
	{
		$comment = $this->createMock(CommentInterface::class);
		$comment->method('id')->willReturn(7);
		$builder = $this->createMock(EntityViewBuilder::class);
		$builder
			->expects($this->once())
			->method('view')
			->with($comment, 'full', null)
			->willReturn(['#markup' => 'body']);
		$this->useServices([
			'entity_type.manager' => $this->entityTypes([], ['comment' => $builder]),
		]);

		$build = comment_view($comment, null);
		$this->assertSame('body', $build['#markup']);
		$this->assertSame("<a id=\"comment-7\"></a>\n", $build['#prefix']);
	}

	public function testCommentBuildContentReturnsTheViewAndRecordsTheContentRefusal(): void
	{
		$comment = $this->createMock(CommentInterface::class);
		$builder = $this->createMock(EntityViewBuilder::class);
		$builder
			->expects($this->once())
			->method('view')
			->with($comment, 'full', null)
			->willReturn(['#markup' => 'c']);
		$this->useServices([
			'entity_type.manager' => $this->entityTypes([], ['comment' => $builder]),
		]);

		$this->assertSame(['#markup' => 'c'], comment_build_content($comment, null));
		$this->assertContains(
			'comment_build_content()',
			array_column(CompatibilityRecord::all(), 'shim'),
		);
	}

	public function testCommentNodeViewWithoutANodeAddsNothing(): void
	{
		$node = (object) [];
		comment_node_view($node, 'full');
		$this->assertFalse(isset($node->content));
	}

	public function testCommentNodePageAdditionsWithoutANodeIsEmpty(): void
	{
		$this->assertSame([], comment_node_page_additions((object) []));
	}

	public function testCommentNewPageCountIsNullWithoutACommentField(): void
	{
		$this->assertNull(comment_new_page_count(60, 2, (object) []));

		$node = $this->createMock(NodeInterface::class);
		$node->method('getEntityTypeId')->willReturn('node');
		$node->method('bundle')->willReturn('article');
		$fields = $this->createMock(EntityFieldManagerInterface::class);
		$fields->method('getFieldDefinitions')->willReturn([]);
		$this->useServices(['entity_field.manager' => $fields]);

		$this->assertNull(comment_new_page_count(60, 2, $node));
	}

	public function testCommentNewPageCountFlatModeOpensThePageOfTheFirstNewComment(): void
	{
		$node = $this->commentFieldNode(COMMENT_MODE_FLAT, 50);

		$this->assertSame(['page' => 1], comment_new_page_count(110, 20, $node));
	}

	public function testCommentNewPageCountFlatModeIsNullOnTheFirstPage(): void
	{
		$node = $this->commentFieldNode(COMMENT_MODE_FLAT, 50);

		$this->assertNull(comment_new_page_count(60, 58, $node));
	}

	public function testCommentNewPageCountIsNullWhenAllCommentsFitOnOnePage(): void
	{
		$node = $this->commentFieldNode(COMMENT_MODE_FLAT, 50);

		$this->assertNull(comment_new_page_count(40, 5, $node));
	}

	public function testCommentNewPageCountThreadedModeOpensThePageOfTheFirstNewThread(): void
	{
		$database = $this->threadDatabase(
			['05/', '02.00/'],
			['01/', '01.00/', '02/', '02.00/', '03/', '05/'],
		);
		$node = $this->commentFieldNode(COMMENT_MODE_THREADED, 2, $database);

		$this->assertSame(['page' => 1], comment_new_page_count(6, 2, $node));
	}

	public function testCommentNewPageCountThreadedModeIsNullOnTheFirstPage(): void
	{
		$database = $this->threadDatabase(['01/'], ['01/', '01.00/', '02/']);
		$node = $this->commentFieldNode(COMMENT_MODE_THREADED, 2, $database);

		$this->assertNull(comment_new_page_count(3, 1, $node));
	}

	public function testCommentNewPageCountThreadedModeIsNullWithoutNewReplies(): void
	{
		$database = $this->threadDatabase([], ['01/', '02/', '03/']);
		$node = $this->commentFieldNode(COMMENT_MODE_THREADED, 2, $database);

		$this->assertNull(comment_new_page_count(3, 0, $node));
	}

	public function testCommentReplyIsEmptyForAUserWhoMayNotPost(): void
	{
		$node = $this->createMock(NodeInterface::class);
		$node->method('getEntityTypeId')->willReturn('node');
		$node->method('bundle')->willReturn('article');
		$definition = $this->createMock(FieldDefinitionInterface::class);
		$definition->method('getType')->willReturn('comment');
		$fields = $this->createMock(EntityFieldManagerInterface::class);
		$fields->method('getFieldDefinitions')->willReturn(['comment' => $definition]);
		$account = $this->createMock(AccountInterface::class);
		$account->method('hasPermission')->willReturn(false);
		$this->useServices(['entity_field.manager' => $fields, 'current_user' => $account]);

		$this->assertSame([], comment_reply($node));
	}

	/**
	 * @param list<string> $newThreads
	 * @param list<string> $allThreads
	 */
	private function threadDatabase(array $newThreads, array $allThreads): Connection&MockObject
	{
		$database = $this->createMock(Connection::class);
		$database
			->method('select')
			->willReturnOnConsecutiveCalls(
				$this->threadSelect($newThreads),
				$this->threadSelect($allThreads),
			);
		return $database;
	}

	/**
	 * @param list<string> $threads
	 */
	private function threadSelect(array $threads): SelectInterface&MockObject
	{
		$statement = $this->createMock(StatementInterface::class);
		$statement->method('fetchCol')->willReturn($threads);
		$select = $this->createMock(SelectInterface::class);
		$select->method('fields')->willReturnSelf();
		$select->method('condition')->willReturnSelf();
		$select->method('orderBy')->willReturnSelf();
		$select->method('range')->willReturnSelf();
		$select->method('execute')->willReturn($statement);
		return $select;
	}

	private function commentFieldNode(
		int $mode,
		int $perPage,
		?Connection $database = null,
	): NodeInterface&MockObject {
		$node = $this->createMock(NodeInterface::class);
		$node->method('getEntityTypeId')->willReturn('node');
		$node->method('bundle')->willReturn('article');
		$node->method('id')->willReturn(7);
		$definition = $this->createMock(FieldDefinitionInterface::class);
		$definition->method('getType')->willReturn('comment');
		$fields = $this->createMock(EntityFieldManagerInterface::class);
		$fields->method('getFieldDefinitions')->willReturn(['comment' => $definition]);
		$config = $this->createMock(FieldConfig::class);
		$config
			->method('getSetting')
			->willReturnMap([['default_mode', $mode], ['per_page', $perPage]]);
		$configs = $this->createMock(EntityStorageInterface::class);
		$configs->method('load')->willReturn($config);
		$services = ['entity_field.manager' => $fields];
		if ($database !== null) {
			$services['database'] = $database;
		}
		$this->wire(['field_config' => $configs], $services);
		return $node;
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

	public function testCommentDisplayPageCountsTheEarlierThreadedComments(): void
	{
		$comment = $this->commentWithThread(3, '03/', 5);
		$others = [
			1 => $this->commentWithThread(1, '01/', 5),
			2 => $this->commentWithThread(2, '02/', 5),
			4 => $this->commentWithThread(4, '04/', 5),
		];
		$query = $this->createMock(QueryInterface::class);
		$query->method('accessCheck')->willReturnSelf();
		$query->method('condition')->willReturnSelf();
		$query->method('execute')->willReturn(array_keys($others));
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('load')->willReturn($comment);
		$storage->method('getQuery')->willReturn($query);
		$storage->method('loadMultiple')->willReturn($others);
		$manager = $this->createMock(EntityTypeManagerInterface::class);
		$manager->method('getStorage')->willReturn($storage);
		$account = $this->createMock(AccountInterface::class);
		$account->method('hasPermission')->willReturn(false);
		$state = new class {
			public function get($name, $default = null)
			{
				return $name === 'comment_default_per_page_article' ? 2 : $default;
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$services = [
			'entity_type.manager' => $manager,
			'current_user' => $account,
			'state' => $state,
		];
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
		$this->assertSame(1.0, comment_get_display_page(3, 'article'));
	}

	private function commentWithThread(int $cid, string $thread, int $nid): CommentInterface
	{
		$comment = $this->createMock(CommentInterface::class);
		$comment->method('id')->willReturn($cid);
		$comment->method('getCommentedEntityId')->willReturn($nid);
		$comment
			->method('get')
			->willReturnCallback(static fn(string $field): object => (object) ['value' => $thread]);
		return $comment;
	}

	private function account(bool $admin, bool $authenticated, int $id): AccountInterface
	{
		$account = $this->createMock(AccountInterface::class);
		$account
			->method('hasPermission')
			->willReturnMap([['administer comments', $admin], ['edit own comments', true]]);
		$account->method('isAuthenticated')->willReturn($authenticated);
		$account->method('id')->willReturn($id);
		return $account;
	}

	private function noPermissions(): AccountInterface&MockObject
	{
		$account = $this->createMock(AccountInterface::class);
		$account->method('hasPermission')->willReturn(false);
		return $account;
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

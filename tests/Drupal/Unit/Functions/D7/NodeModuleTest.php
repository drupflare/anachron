<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

require_once dirname(__DIR__, 5) . '/src/Drupal/functions/field.php';

require_once dirname(__DIR__, 5) . '/vendor/drupal/core/modules/comment/src/CommentInterface.php';
require_once dirname(__DIR__, 3) . '/Utils/search-index-interface.php';

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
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
use Drupal\node\NodeGrantDatabaseStorageInterface;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupflare\Anachron\Drupal\Entity\WrappedConfigEntity;
use Drupflare\Anachron\Php\CompatibilityRecord;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class NodeModuleTest extends TestCase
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

	public function testAWrappedTypeAnswersIssetFromItsProperties(): void
	{
		$type = $this->createStub(NodeTypeInterface::class);
		$type->method('get')->willReturnMap([['type', 'page'], ['missing', null]]);
		$wrapped = new WrappedConfigEntity($type);

		$this->assertTrue(isset($wrapped->type));
		$this->assertFalse(isset($wrapped->missing));
		$this->assertSame('Administer users', user_permission()['administer users']['title']);
	}

	public function testNodeTypeGetTypesAndGetTypeWrapEachType(): void
	{
		$type = $this->createMock(NodeTypeInterface::class);
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->method('loadMultiple')->willReturn(['page' => $type]);
		$storage->method('load')->willReturnMap([['page', $type], ['missing', null]]);
		$this->wire(['node_type' => $storage]);

		$types = node_type_get_types();
		$this->assertSame(['page'], array_keys($types));
		$this->assertInstanceOf(WrappedConfigEntity::class, $types['page']);
		$this->assertInstanceOf(WrappedConfigEntity::class, node_type_get_type('page'));
		$this->assertFalse(node_type_get_type('missing'));
	}

	public function testNodeDeleteMultipleSkipsAnEmptyList(): void
	{
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage->expects($this->never())->method('loadMultiple');
		$this->wire(['node' => $storage]);

		node_delete_multiple([]);
	}

	public function testNodeDeleteRemovesTheLoadedNode(): void
	{
		$node = $this->createMock(ConfigEntityInterface::class);
		$storage = $this->createMock(EntityStorageInterface::class);
		$storage
			->method('loadMultiple')
			->with([3])
			->willReturn([3 => $node]);
		$storage
			->expects($this->once())
			->method('delete')
			->with([3 => $node]);
		$this->wire(['node' => $storage]);

		node_delete(3);
	}

	public function testNodeSaveInsertsANewNodeFromTheObject(): void
	{
		$entity = $this->createMock(ContentEntityInterface::class);
		$entity->method('isNew')->willReturn(true);
		$entity->method('id')->willReturn(7);
		$entity->method('getRevisionId')->willReturn(9);
		$entity
			->method('hasField')
			->willReturnCallback(static fn(string $name): bool => $name === 'title');
		$entity->expects($this->once())->method('set')->with('title', 'Hello');
		$entity->expects($this->once())->method('save');
		$nodes = $this->createMock(EntityStorageInterface::class);
		$nodes->method('create')->willReturn($entity);
		$time = $this->createMock(TimeInterface::class);
		$time->method('getRequestTime')->willReturn(1000);
		$this->wire(['node' => $nodes], ['datetime.time' => $time]);

		$node = (object) ['type' => 'page', 'title' => 'Hello', 'is_new' => true];
		$this->assertSame(SAVED_NEW, node_save($node));
		$this->assertSame(7, $node->nid);
		$this->assertSame(9, $node->vid);
		$this->assertSame(1000, $node->changed);
	}

	public function testNodeObjectPrepareFillsTheDefaultsOfANewNode(): void
	{
		$state = $this->createMock(StateInterface::class);
		$state->method('get')->willReturnArgument(1);
		$user = $this->account(false, true, 4);
		$time = $this->createMock(TimeInterface::class);
		$time->method('getRequestTime')->willReturn(1000);
		$types = $this->createMock(EntityStorageInterface::class);
		$types->method('load')->willReturn(null);
		$this->wire(
			['node_type' => $types],
			[
				'state' => $state,
				'current_user' => $user,
				'datetime.time' => $time,
				'module_handler' => $this->moduleHandler(),
			],
		);

		$node = (object) ['type' => 'page'];
		node_object_prepare($node);
		$this->assertSame([1, 1, 0], [$node->status, $node->promote, $node->sticky]);
		$this->assertSame([4, 1000, false], [$node->uid, $node->created, $node->revision]);
	}

	public function testNodeHookReportsTheHooksOfTheBaseModule(): void
	{
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$handler->method('hasImplementations')->with('view', 'node')->willReturn(true);
		$types = $this->createMock(EntityStorageInterface::class);
		$types->method('load')->willReturn(null);
		$this->wire(['node_type' => $types], ['module_handler' => $handler]);

		$this->assertTrue(node_hook((object) ['type' => 'page'], 'view'));
		$this->assertTrue(node_hook('page', 'view'));
	}

	public function testNodeTagNewRecordsTheRefusalWithoutTheHistoryModule(): void
	{
		$account = $this->createMock(AccountInterface::class);
		$account->method('id')->willReturn(4);
		$modules = $this->createMock(ModuleHandlerInterface::class);
		$modules->method('moduleExists')->with('history')->willReturn(false);
		$this->useServices(['current_user' => $account, 'module_handler' => $modules]);
		$node = $this->createMock(NodeInterface::class);

		node_tag_new($node);
		$this->assertContains('node_tag_new()', array_column(CompatibilityRecord::all(), 'shim'));
	}

	public function testNodeBuildContentReturnsTheViewAndRecordsTheContentRefusal(): void
	{
		$node = $this->createMock(NodeInterface::class);
		$builder = $this->createMock(EntityViewBuilder::class);
		$builder
			->expects($this->once())
			->method('view')
			->with($node, 'full', null)
			->willReturn(['#markup' => 'node']);
		$this->useServices(['entity_type.manager' => $this->entityTypes([], ['node' => $builder])]);

		$this->assertSame(['#markup' => 'node'], node_build_content($node));
		$this->assertContains(
			'node_build_content()',
			array_column(CompatibilityRecord::all(), 'shim'),
		);
	}

	public function testNodeBuildContentOfANonNodeBuildsNothing(): void
	{
		$this->useServices([]);
		$this->assertSame([], node_build_content((object) []));
		$this->assertContains(
			'node_build_content()',
			array_column(CompatibilityRecord::all(), 'shim'),
		);
	}

	public function testNodeFormSubmitBuildNodeRunsTheFormHandlersAndReturnsTheNode(): void
	{
		$this->useServices(['module_handler' => $this->moduleHandler()]);
		$log = [];
		$node = (object) [];
		$form = [
			'#submit' => [
				static function () use (&$log): void {
					$log[] = 'form';
				},
			],
		];
		$form_state = [
			'node' => $node,
			'submit_handlers' => [
				static function () use (&$log): void {
					$log[] = 'button';
				},
			],
		];

		self::assertSame($node, node_form_submit_build_node($form, $form_state));
		self::assertSame(['form'], $log);
	}

	public function testNodeFormSubmitWithoutANodeSavesNothing(): void
	{
		$form_state = [];
		node_form_submit([], $form_state);
		$this->assertSame([], $form_state);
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

	public function testNodeAccessDenyFromAHookRefusesEvenWhenAnotherHookAllows(): void
	{
		$node = $this->createMock(NodeInterface::class);
		$node->expects($this->never())->method('access');
		$this->useHooks([AccessResult::forbidden(), AccessResult::allowed()]);

		$this->assertFalse(
			node_access('view', $node, $this->accountWithPermissions(['access content'])),
		);
	}

	public function testNodeAccessAllowFromAHookGrantsWithoutTheGrants(): void
	{
		$node = $this->createMock(NodeInterface::class);
		$node->expects($this->never())->method('access');
		$this->useHooks([AccessResult::neutral(), AccessResult::allowed()]);

		$this->assertTrue(
			node_access('update', $node, $this->accountWithPermissions(['access content'])),
		);
	}

	public function testNodeAccessWithNoOpinionFromHooksReadsTheGrantsOnce(): void
	{
		$node = $this->createMock(NodeInterface::class);
		$node->expects($this->never())->method('access');
		$grants = $this->createMock(NodeGrantDatabaseStorageInterface::class);
		$grants
			->expects($this->once())
			->method('access')
			->with($node, 'update', $this->anything())
			->willReturn(AccessResult::allowed());
		$this->useHooks([AccessResult::neutral()], grants: $grants);

		$this->assertTrue(
			node_access('update', $node, $this->accountWithPermissions(['access content'])),
		);
	}

	public function testNodeAccessOwnUnpublishedNodeNeedsViewOwnUnpublished(): void
	{
		$account = $this->accountWithPermissions([
			'access content',
			'view own unpublished content',
		]);
		$account->method('isAuthenticated')->willReturn(true);
		$account->method('id')->willReturn(5);
		$node = $this->createMock(NodeInterface::class);
		$node->method('isPublished')->willReturn(false);
		$node->method('getOwnerId')->willReturn(5);
		$node->expects($this->never())->method('access');
		$this->useHooks([AccessResult::neutral()]);

		$this->assertTrue(node_access('view', $node, $account));
	}

	public function testNodeAccessBypassGrantsBeforeAnyHook(): void
	{
		$node = $this->createMock(NodeInterface::class);
		$node->expects($this->never())->method('access');
		$this->useHooks([AccessResult::forbidden()], never: true);

		$this->assertTrue(
			node_access('delete', $node, $this->accountWithPermissions(['bypass node access'])),
		);
	}

	public function testNodeAccessWithoutAccessContentDeniesBeforeAnyHook(): void
	{
		$node = $this->createMock(NodeInterface::class);
		$node->expects($this->never())->method('access');
		$this->useHooks([AccessResult::allowed()], never: true);

		$this->assertFalse(node_access('view', $node, $this->accountWithPermissions([])));
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useNodeServices(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn(string $id) => $services[$id]);
		\Drupal::setContainer($container);
	}

	/**
	 * @param AccessResult[] $results
	 */
	private function useHooks(
		array $results,
		bool $never = false,
		?NodeGrantDatabaseStorageInterface $grants = null,
	): void {
		$handler = $this->createMock(ModuleHandlerInterface::class);
		$invoke = $handler->expects($never ? $this->never() : $this->once());
		$invoke->method('invokeAll')->with('node_access')->willReturn($results);
		$services = ['module_handler' => $handler];
		if ($grants !== null) {
			$services['node.grant_storage'] = $grants;
		}
		$this->useNodeServices($services);
	}

	/**
	 * @param string[] $permissions
	 */
	private function accountWithPermissions(array $permissions): AccountInterface
	{
		$account = $this->createMock(AccountInterface::class);
		$account
			->method('hasPermission')
			->willReturnCallback(
				fn(string $permission): bool => in_array($permission, $permissions, true),
			);
		return $account;
	}

	public function testTheNodeActionsAreListedAndSetTheirProperty(): void
	{
		$this->useNodeServices([
			'string_translation' => $this->createMock(TranslationInterface::class),
		]);

		$node = (object) ['status' => 0, 'sticky' => 1];
		foreach (['node_publish_action', 'node_make_unsticky_action'] as $action) {
			self::assertArrayHasKey($action, node_action_info());
			$action($node);
		}

		self::assertSame([1, 0], [$node->status, $node->sticky]);
		self::assertArrayHasKey('node_unpromote_action', node_action_info());
	}
}

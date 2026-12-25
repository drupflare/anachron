<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\comment\CommentInterface;
use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldTypePluginManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\FieldConfigInterface;
use Drupal\field\FieldStorageConfigInterface;
use Drupal\file\FileInterface;
use Drupal\node\NodeAccessControlHandler;
use Drupal\user\UserInterface;
use Drupal\user\UserNameValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationList;

require_once __DIR__ . '/../../../../../vendor/drupal/core/includes/theme.inc';
require_once __DIR__ .
	'/../../../../../vendor/drupal/core/modules/comment/src/CommentInterface.php';
require_once __DIR__ . '/../../../../../vendor/drupal/core/modules/file/src/FileInterface.php';

final class D12RemovedTest extends TestCase
{
	protected function tearDown(): void
	{
		Drupal::unsetContainer();
		parent::tearDown();
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$repository = $this->createStub(EntityTypeRepositoryInterface::class);
		$repository->method('getEntityTypeFromClass')->willReturnCallback(
			static fn(string $class) => match ($class) {
				FieldStorageConfig::class => 'field_storage_config',
				FieldConfig::class => 'field_config',
				default => 'user',
			},
		);
		$services += ['entity_type.repository' => $repository];
		$container = $this->createStub(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => isset($services[$id]));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		Drupal::setContainer($container);
	}

	private function account(bool $anonymous): AccountInterface
	{
		$account = $this->createStub(AccountInterface::class);
		$account->method('isAnonymous')->willReturn($anonymous);
		return $account;
	}

	public function testCommentUriPointsAtTheCommentWithItsAnchor(): void
	{
		$comment = $this->createStub(CommentInterface::class);
		$comment->method('id')->willReturn(42);

		self::assertSame(
			['path' => 'comment/42', 'options' => ['fragment' => 'comment-42']],
			anachron_comment_uri($comment),
		);
	}

	public function testCommentUriFollowsTheCommentId(): void
	{
		$comment = $this->createStub(CommentInterface::class);
		$comment->method('id')->willReturn(7);

		self::assertSame('comment/7', anachron_comment_uri($comment)['path']);
	}

	public function testFileGetContentHeadersReturnsTheDrupalSevenHeaders(): void
	{
		$file = $this->createStub(FileInterface::class);
		$file->method('getMimeType')->willReturn('image/png');
		$file->method('getSize')->willReturn(1234);

		self::assertSame(
			['Content-Type' => 'image/png', 'Content-Length' => 1234, 'Cache-Control' => 'private'],
			anachron_file_get_content_headers($file),
		);
	}

	public function testFileGetContentHeadersReportsAnEmptyFile(): void
	{
		$file = $this->createStub(FileInterface::class);
		$file->method('getMimeType')->willReturn('application/pdf');
		$file->method('getSize')->willReturn(0);

		self::assertSame(
			[
				'Content-Type' => 'application/pdf',
				'Content-Length' => 0,
				'Cache-Control' => 'private',
			],
			anachron_file_get_content_headers($file),
		);
	}

	public function testImageFilterKeywordAnchorsToTheEdges(): void
	{
		self::assertSame(0, anachron_image_filter_keyword('top', 100, 40));
		self::assertSame(0, anachron_image_filter_keyword('left', 100, 40));
		self::assertSame(60, anachron_image_filter_keyword('bottom', 100, 40));
		self::assertSame(60, anachron_image_filter_keyword('right', 100, 40));
	}

	public function testImageFilterKeywordCentersAndPassesNumbersThrough(): void
	{
		self::assertSame(30, anachron_image_filter_keyword('center', 100, 40));
		self::assertSame(12, anachron_image_filter_keyword(12, 100, 40));
	}

	public function testNodeTitleListIsFalseWithoutRows(): void
	{
		self::assertFalse(anachron_node_title_list([]));
	}

	public function testNodeTitleListLinksEachNodeUnderItsTitle(): void
	{
		$rows = [
			(object) ['nid' => 3, 'title' => 'First', 'comment_count' => 0],
			(object) ['nid' => 4, 'title' => 'Second', 'comment_count' => 0],
		];

		$list = anachron_node_title_list($rows, 'Recent');

		self::assertSame('item_list__node', $list['#theme']);
		self::assertSame('Recent', $list['#title']);
		self::assertCount(2, $list['#items']);
		self::assertStringContainsString('>First</a>', $list['#items'][0]);
		self::assertStringContainsString('>Second</a>', $list['#items'][1]);
	}

	public function testNodeMarkIsReadForAnonymousVisitors(): void
	{
		$this->container(['current_user' => $this->account(true)]);

		self::assertSame(MARK_READ, anachron_node_mark(3, PHP_INT_MAX));
	}

	public function testNodeMarkIsReadWithoutTheHistoryModule(): void
	{
		$this->container(['current_user' => $this->account(false)]);

		self::assertSame(MARK_READ, anachron_node_mark(3, PHP_INT_MAX));
	}

	public function testNodeAddBodyFieldCreatesTheFieldAndTheInstance(): void
	{
		$storage = $this->createMock(FieldStorageConfigInterface::class);
		$storage->expects(self::once())->method('save');
		$instance = $this->createMock(FieldConfigInterface::class);
		$instance->expects(self::once())->method('save');

		$fieldStorages = $this->createMock(EntityStorageInterface::class);
		$fieldStorages->method('loadMultiple')->willReturn([]);
		$fieldStorages->method('load')->willReturn(null);
		$fieldStorages->method('loadByProperties')->willReturn([]);
		$fieldStorages->expects(self::once())->method('create')->willReturn($storage);
		$instances = $this->createMock(EntityStorageInterface::class);
		$instances->method('load')->willReturn(null);
		$instances
			->expects(self::once())
			->method('create')
			->with(
				self::callback(
					static fn(array $values): bool => $values['bundle'] === 'article' &&
						$values['field_name'] === 'body' &&
						$values['label'] === 'Body',
				),
			)
			->willReturn($instance);

		$formDisplay = $this->createMock(EntityFormDisplayInterface::class);
		$formDisplay->method('setComponent')->willReturnSelf();
		$formDisplay->expects(self::once())->method('save');
		$viewDisplay = $this->createMock(EntityViewDisplayInterface::class);
		$viewDisplay->method('setComponent')->willReturnSelf();
		$viewDisplay->expects(self::once())->method('save');
		$displays = $this->createStub(EntityDisplayRepositoryInterface::class);
		$displays->method('getFormDisplay')->willReturn($formDisplay);
		$displays->method('getViewDisplay')->willReturn($viewDisplay);

		$entityTypes = $this->createStub(EntityTypeManagerInterface::class);
		$entityTypes
			->method('getStorage')
			->willReturnMap([
				['field_storage_config', $fieldStorages],
				['field_config', $instances],
			]);
		$entityTypes
			->method('getDefinition')
			->willReturn($this->createStub(EntityTypeInterface::class));
		$moduleHandler = $this->createStub(ModuleHandlerInterface::class);
		$moduleHandler->method('invokeAll')->willReturn([]);
		$this->container([
			'entity_type.manager' => $entityTypes,
			'plugin.manager.field.field_type' => $this->createStub(
				FieldTypePluginManagerInterface::class,
			),
			'entity_display.repository' => $displays,
			'module_handler' => $moduleHandler,
		]);

		anachron_node_add_body_field((object) ['type' => 'article']);
	}

	public function testNodeAddBodyFieldLeavesAnExistingBodyAlone(): void
	{
		$storage = $this->createStub(FieldStorageConfigInterface::class);
		$storage->method('getName')->willReturn('body');
		$storage->method('getTargetEntityTypeId')->willReturn('node');
		$storage->method('getBundles')->willReturn(['article' => 'article']);
		$instance = $this->createStub(FieldConfigInterface::class);

		$fieldStorages = $this->createMock(EntityStorageInterface::class);
		$fieldStorages->method('loadMultiple')->willReturn([$storage]);
		$fieldStorages->expects(self::never())->method('create');
		$instances = $this->createMock(EntityStorageInterface::class);
		$instances->method('load')->willReturn($instance);
		$instances->expects(self::never())->method('create');

		$entityTypes = $this->createStub(EntityTypeManagerInterface::class);
		$entityTypes
			->method('getStorage')
			->willReturnMap([
				['field_storage_config', $fieldStorages],
				['field_config', $instances],
			]);
		$this->container(['entity_type.manager' => $entityTypes]);

		anachron_node_add_body_field((object) ['type' => 'article']);
	}

	public function testNodeAccessViewAllNodesIsTrueWithoutNodeGrants(): void
	{
		$handlers = $this->createStub(ModuleHandlerInterface::class);
		$handlers->method('hasImplementations')->willReturn(false);
		$this->container(['module_handler' => $handlers]);

		self::assertTrue(anachron_node_access_view_all_nodes($this->account(false)));
	}

	public function testNodeAccessViewAllNodesAsksTheNodeAccessHandler(): void
	{
		$account = $this->account(false);
		$handler = $this->createMock(NodeAccessControlHandler::class);
		$handler
			->expects(self::once())
			->method('checkAllGrants')
			->with($account)
			->willReturn(false);
		$entityTypes = $this->createStub(EntityTypeManagerInterface::class);
		$entityTypes->method('getAccessControlHandler')->willReturn($handler);
		$handlers = $this->createStub(ModuleHandlerInterface::class);
		$handlers->method('hasImplementations')->willReturn(true);
		$this->container([
			'entity_type.manager' => $entityTypes,
			'module_handler' => $handlers,
		]);

		self::assertFalse(anachron_node_access_view_all_nodes($account));
	}

	public function testSystemAdminCompactModeReadsTheVisitorCookie(): void
	{
		$request = Request::create('/', 'GET', [], ['Drupal_visitor_admin_compact_mode' => 'on']);
		$requests = new RequestStack();
		$requests->push($request);
		$this->container(['request_stack' => $requests]);

		self::assertSame('on', anachron_system_admin_compact_mode());
	}

	public function testSystemAdminCompactModeFallsBackToTheVariable(): void
	{
		$requests = new RequestStack();
		$requests->push(Request::create('/'));
		$state = $this->createStub(StateInterface::class);
		$state->method('get')->willReturn(true);
		$this->container(['request_stack' => $requests, 'state' => $state]);

		self::assertTrue(anachron_system_admin_compact_mode());
	}

	public function testUserValidateNameIsNullForAValidName(): void
	{
		$validator = $this->createStub(UserNameValidator::class);
		$validator->method('validateName')->willReturn(new ConstraintViolationList([]));
		$this->container(['user.name_validator' => $validator]);

		self::assertNull(anachron_user_validate_name('alice'));
	}

	public function testUserValidateNameReturnsTheFirstViolationMessage(): void
	{
		$violation = $this->createStub(ConstraintViolationInterface::class);
		$violation->method('getMessage')->willReturn('The username cannot begin with a space.');
		$validator = $this->createStub(UserNameValidator::class);
		$validator->method('validateName')->willReturn(new ConstraintViolationList([$violation]));
		$this->container(['user.name_validator' => $validator]);

		self::assertSame(
			'The username cannot begin with a space.',
			anachron_user_validate_name(' alice'),
		);
	}

	public function testUserIsBlockedIsFalseWithoutAUser(): void
	{
		$this->container(['entity_type.manager' => $this->userStorage([])]);

		self::assertFalse(anachron_user_is_blocked('alice'));
	}

	public function testUserIsBlockedIsTrueForABlockedUser(): void
	{
		$user = $this->createStub(UserInterface::class);
		$user->method('isBlocked')->willReturn(true);
		$this->container(['entity_type.manager' => $this->userStorage([$user])]);

		self::assertTrue(anachron_user_is_blocked('alice'));
	}

	public function testUserIsBlockedIsFalseForAnActiveUser(): void
	{
		$user = $this->createStub(UserInterface::class);
		$user->method('isBlocked')->willReturn(false);
		$this->container(['entity_type.manager' => $this->userStorage([$user])]);

		self::assertFalse(anachron_user_is_blocked('alice'));
	}

	/**
	 * @param list<UserInterface> $users
	 */
	private function userStorage(array $users): EntityTypeManagerInterface
	{
		$storage = $this->createStub(EntityStorageInterface::class);
		$storage->method('loadByProperties')->willReturn($users);
		$entityTypes = $this->createStub(EntityTypeManagerInterface::class);
		$entityTypes->method('getStorage')->willReturn($storage);
		return $entityTypes;
	}
}

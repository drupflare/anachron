<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Entity;

use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class LegacyEntityTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node'];

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installEntitySchema('node');
		$this->installSchema('node', ['node_access']);
		$this->installConfig(['node', 'filter']);
		NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
		FieldStorageConfig::create([
			'field_name' => 'body',
			'entity_type' => 'node',
			'type' => 'text_with_summary',
		])->save();
		node_add_body_field(NodeType::load('page'));
	}

	protected static function getTestModules(): array
	{
		return ['entity_hook_example'];
	}

	public function testADrupalSevenNodeHookReadsScalarsAndItsWritesAreSaved(): void
	{
		unset($GLOBALS['entity_hook_example_seen'], $GLOBALS['entity_hook_example_insert']);
		$node = Node::create(['type' => 'page', 'title' => 'hello', 'body' => ['value' => 'Text']]);
		$node->save();

		self::assertSame('HELLO', $node->getTitle());
		self::assertSame(
			['type' => 'page', 'is_new' => true, 'body' => 'Text'],
			$GLOBALS['entity_hook_example_seen'],
		);
		self::assertSame(['node', 'HELLO'], $GLOBALS['entity_hook_example_insert']);
	}

	private function view(): LegacyEntity
	{
		$node = Node::create(['type' => 'page', 'title' => 'Hello', 'body' => ['value' => 'Text']]);
		$node->save();
		return new LegacyEntity($node);
	}

	public function testSingleValuedBaseFieldsReadAsScalars(): void
	{
		$view = $this->view();

		self::assertSame('HELLO', $view->title);
		self::assertSame('page', $view->type);
		self::assertEquals(1, $view->nid);
		self::assertTrue(isset($view->title));
	}

	public function testTheOriginalEntityIsOneObjectThatKeepsWhatIsSetOnIt(): void
	{
		$view = $this->view();
		$view->getEntity()->setOriginal(Node::load($view->nid));

		$view->original->metadata = [];
		$view->original->metadata += ['width' => null];

		self::assertSame($view->original, $view->original);
		self::assertSame(['width' => null], $view->original->metadata);
	}

	public function testEntityUriGivesTheDrupalSevenPathArray(): void
	{
		$view = $this->view();
		$uri = entity_uri('node', $view);

		self::assertSame('node/1', $uri['path']);
		self::assertSame('node', $uri['options']['entity_type']);
	}

	public function testItSatisfiesAStdClassTypeHint(): void
	{
		$view = $this->view();
		$take = static fn(\stdClass $entity): mixed => $entity->title;

		self::assertSame('HELLO', $take($view));
	}

	public function testAConfigurableFieldReadsAsTheDrupalSevenArray(): void
	{
		$view = $this->view();

		self::assertSame('Text', $view->body[LANGUAGE_NONE][0]['value']);
	}

	public function testAWriteGoesToTheEntity(): void
	{
		$view = $this->view();
		$view->title = 'Changed';

		self::assertSame('Changed', $view->getEntity()->getTitle());
	}

	public function testAFieldArrayEditedInPlaceReachesTheEntityAtCommit(): void
	{
		$view = $this->view();
		$view->body[LANGUAGE_NONE][0]['value'] = 'Edited';
		$view->commit();

		self::assertSame('Edited', $view->getEntity()->get('body')->value);
	}

	public function testAnUnknownPropertyLivesInTheOverlay(): void
	{
		$view = $this->view();
		$view->path['pathauto'] = true;

		self::assertTrue($view->path['pathauto']);
		self::assertNull($view->nothing_here);
	}

	public function testSavingAViewPersistsItsInPlaceEditsAndACloneIsACopy(): void
	{
		$view = $this->view();
		$copy = clone $view;
		$copy->title = 'Copy';
		$view->body[LANGUAGE_NONE][0]['value'] = 'Saved';
		node_save($view);

		self::assertSame('HELLO', $view->title);
		self::assertSame('Saved', Node::load($view->nid)->get('body')->value);
	}

	public function testEntityLoadGivesADrupalSevenCallerTheDrupalSevenView(): void
	{
		$nid = $this->view()->nid;
		$directory = sys_get_temp_dir() . '/anachron_d7_loader_' . getmypid();
		is_dir($directory) || mkdir($directory);
		file_put_contents("$directory/loader.info", "name = Loader\n");
		file_put_contents(
			"$directory/loader.module",
			"<?php\nfunction anachron_test_d7_load(\$id) {\n\treturn entity_load('node', [\$id]);\n}\n",
		);
		require_once "$directory/loader.module";

		self::assertInstanceOf(LegacyEntity::class, anachron_test_d7_load($nid)[$nid]);
		self::assertNotInstanceOf(LegacyEntity::class, entity_load('node', [$nid])[$nid]);
	}

	public function testEntityInfoFillsTheStaticThatEntityApiReads(): void
	{
		$info = entity_get_info();

		self::assertSame($info['node'], drupal_static('entity_get_info')['node']);
	}

	public function testMethodCallsGoToTheEntityAndUnwrapReturnsIt(): void
	{
		$view = $this->view();

		self::assertSame('node', $view->getEntityTypeId());
		self::assertSame($view->getEntity(), LegacyEntity::unwrap($view));
		self::assertTrue(LegacyEntity::wrap($view->getEntity()) instanceof LegacyEntity);
	}
}

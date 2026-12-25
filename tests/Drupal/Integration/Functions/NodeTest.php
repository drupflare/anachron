<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupal\Core\Field\Entity\BaseFieldOverride;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class NodeTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node'];

	protected static function getTestModules(): array
	{
		return ['node_info_example'];
	}

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installEntitySchema('node');
		$this->installConfig(['node']);
		NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
	}

	public function testNodeLoadWithoutArgumentsReturnsFalse(): void
	{
		Node::create(['type' => 'page', 'title' => 'First'])->save();
		Node::create(['type' => 'page', 'title' => 'Second'])->save();

		self::assertFalse(node_load());
	}

	public function testNodeTypesRebuildCreatesTheDeclaredTypesAndRecordsWhatItDropped(): void
	{
		CompatibilityRecord::reset();
		node_types_rebuild();

		self::assertSame('Example event', NodeType::load('example_event')?->label());
		self::assertSame('An event.', NodeType::load('example_event')?->getDescription());
		self::assertNotNull(NodeType::load('example_page'));
		$notes = array_column(CompatibilityRecord::all(), 'detail', 'outcome');
		self::assertSame(
			'Name',
			BaseFieldOverride::loadByName('node', 'example_event', 'title')?->getLabel(),
		);
		self::assertStringContainsString('not applied: locked', $notes['changed']);
		self::assertStringContainsString('example_page', $notes['preserved']);
	}

	public function testNodeTypesRebuildLeavesAnExistingTypeAlone(): void
	{
		NodeType::create(['type' => 'example_page', 'name' => 'Mine'])->save();
		node_types_rebuild();

		self::assertSame('Mine', NodeType::load('example_page')?->label());
	}

	public function testNodeLoadByNid(): void
	{
		$node = Node::create(['type' => 'page', 'title' => 'First']);
		$node->save();

		$loaded = node_load($node->id());
		self::assertInstanceOf(Node::class, $loaded);
		self::assertSame($node->id(), $loaded->id());
	}

	public function testEntityLoadNeverWrapsEvenForAViewsCaller(): void
	{
		// assertTrue, not assertInstanceOf: a failure would export the whole entity graph
		require_once __DIR__ . '/../../../fixtures/entity-load-caller.php';
		$node = Node::create(['type' => 'page', 'title' => 'First']);
		$node->save();

		$rows = get_result_entities([$node->id()]);
		self::assertTrue(reset($rows) instanceof Node);
	}

	public function testLoadRowEntitiesWrapsEachRowForViews(): void
	{
		$node = Node::create(['type' => 'page', 'title' => 'First']);
		$node->save();

		$rows = anachron_load_row_entities('node', [$node->id()]);
		$row = reset($rows);
		self::assertTrue($row instanceof LegacyEntity);
		self::assertSame('First', (string) $row->title);
		self::assertSame((string) $node->id(), (string) $row->nid);
		self::assertNull(anachron_load_row_entities('node', 0));
	}
}

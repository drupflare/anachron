<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Database;

use Drupal\block\Entity\Block;
use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;
use Drupflare\Anachron\Drupal\Database\BlockTables;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class BlockTablesTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = [
		'system',
		'user',
		'filter',
		'text',
		'field',
		'node',
		'path_alias',
		'block',
		'block_content',
	];

	protected function setUp(): void
	{
		parent::setUp();
		BlockTables::forget();
		$this->installEntitySchema('user');
		$this->installEntitySchema('node');
		$this->installEntitySchema('path_alias');
		$this->installEntitySchema('block_content');
		$this->installSchema('node', ['node_access']);
		$this->installConfig(['system', 'user', 'node', 'block', 'block_content']);
		$this->container->get('theme_installer')->install(['stark']);
		NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
	}

	/**
	 * Places a block in the stark theme in the content region.
	 *
	 * @param array<string, mixed> $visibility
	 *   The visibility conditions.
	 */
	private function place(
		string $id,
		string $plugin,
		string $provider,
		array $visibility = [],
	): void {
		Block::create([
			'id' => $id,
			'plugin' => $plugin,
			'theme' => 'stark',
			'region' => 'content',
			'weight' => 3,
			'visibility' => $visibility,
			'settings' => [
				'id' => $plugin,
				'label' => 'Label',
				'label_display' => 'visible',
				'provider' => $provider,
			],
		])->save();
	}

	public function testBlockTableHoldsAPlacedBlock(): void
	{
		$this->place('main', 'system_main_block', 'system');

		$row = db_query('SELECT * FROM {block} WHERE module = :module AND delta = :delta', [
			':module' => 'system',
			':delta' => 'main',
		])->fetchObject();

		self::assertGreaterThan(0, (int) $row->bid);
		self::assertSame('stark', $row->theme);
		self::assertSame('content', $row->region);
		self::assertSame(3, (int) $row->weight);
		self::assertSame(1, (int) $row->status);
		self::assertSame(0, (int) $row->custom);
		self::assertSame(0, (int) $row->visibility);
		self::assertSame('', $row->pages);
		self::assertSame('Label', $row->title);
		self::assertSame(-1, (int) $row->cache);
	}

	public function testARawJoinReadsTheRoleAndContentTypeLimits(): void
	{
		$this->place('main', 'system_main_block', 'system', [
			'request_path' => [
				'id' => 'request_path',
				'pages' => "/about\n/contact",
				'negate' => false,
			],
			'user_role' => [
				'id' => 'user_role',
				'roles' => ['anonymous' => 'anonymous'],
				'negate' => false,
			],
			'entity_bundle:node' => [
				'id' => 'entity_bundle:node',
				'bundles' => ['article' => 'article'],
				'negate' => false,
			],
		]);

		$row = db_query(
			'SELECT b.visibility, b.pages, r.rid, t.type FROM {block} b ' .
				'INNER JOIN {block_role} r ON r.module = b.module AND r.delta = b.delta ' .
				'INNER JOIN {block_node_type} t ON t.module = b.module AND t.delta = b.delta ' .
				'WHERE b.module = :module AND b.delta = :delta',
			[':module' => 'system', ':delta' => 'main'],
		)->fetchObject();

		self::assertSame(1, (int) $row->visibility);
		self::assertSame("/about\n/contact", $row->pages);
		self::assertSame('anonymous', $row->rid);
		self::assertSame('article', $row->type);
	}

	public function testANegatedRoleConditionLeavesTheBlockOut(): void
	{
		$this->place('powered', 'system_powered_by_block', 'system', [
			'user_role' => [
				'id' => 'user_role',
				'roles' => ['anonymous' => 'anonymous'],
				'negate' => true,
			],
		]);

		self::assertSame(
			0,
			(int) db_query('SELECT COUNT(*) FROM {block} WHERE delta = :delta', [
				':delta' => 'powered_by',
			])->fetchField(),
		);
	}

	public function testCustomBlocksAndTheirPlacementsReachTheTables(): void
	{
		$custom = BlockContent::create([
			'info' => 'Promo',
			'type' => $this->basicType(),
			'body' => ['value' => '<p>Hi</p>', 'format' => 'basic_html'],
		]);
		$custom->save();
		$this->place('promo', 'block_content:' . $custom->uuid(), 'block_content');

		$row = db_query('SELECT * FROM {block} WHERE module = :module AND delta = :delta', [
			':module' => 'block',
			':delta' => (string) $custom->id(),
		])->fetchObject();
		self::assertSame('stark', $row->theme);
		self::assertSame(
			'Promo',
			db_query('SELECT info FROM {block_custom} WHERE bid = :bid', [
				':bid' => $custom->id(),
			])->fetchField(),
		);
		$body = db_query('SELECT body, format FROM {block_custom} WHERE bid = :bid', [
			':bid' => $custom->id(),
		])->fetchObject();
		self::assertSame('<p>Hi</p>', $body->body);
		self::assertSame('basic_html', $body->format);
	}

	public function testBlockLoadReturnsTheRowOrAStub(): void
	{
		$this->place('main', 'system_main_block', 'system');

		self::assertSame('stark', block_load('system', 'main')->theme);

		$stub = block_load('system', 'nothere');
		self::assertSame('system', $stub->module);
		self::assertSame('nothere', $stub->delta);
		self::assertObjectNotHasProperty('theme', $stub);
	}

	public function testAChangeToAnEntityIsVisibleOnTheNextRead(): void
	{
		$this->place('main', 'system_main_block', 'system', [
			'user_role' => [
				'id' => 'user_role',
				'roles' => ['anonymous' => 'anonymous'],
				'negate' => false,
			],
		]);
		$custom = BlockContent::create([
			'info' => 'Promo',
			'type' => $this->basicType(),
			'body' => ['value' => '<p>Hi</p>', 'format' => 'basic_html'],
		]);
		$custom->save();
		self::assertSame('1', (string) db_query('SELECT COUNT(*) FROM {block_role}')->fetchField());

		$block = Block::load('main');
		$block->set('region', 'footer');
		$block->set('visibility', []);
		$block->save();
		$custom->set('body', ['value' => '<p>Bye</p>', 'format' => 'basic_html']);
		$custom->save();

		self::assertSame(
			'footer',
			db_query("SELECT region FROM {block} WHERE delta = 'main'")->fetchField(),
		);
		self::assertSame('0', (string) db_query('SELECT COUNT(*) FROM {block_role}')->fetchField());
		self::assertSame(
			'<p>Bye</p>',
			db_query('SELECT body FROM {block_custom} WHERE bid = :bid', [
				':bid' => $custom->id(),
			])->fetchField(),
		);
	}

	public function testMentionsAndHandlesNameTheFourTables(): void
	{
		self::assertTrue(BlockTables::handles('block_role'));
		self::assertFalse(BlockTables::handles('block_content'));
		self::assertTrue(BlockTables::mentions('SELECT * FROM {block} b'));
		self::assertFalse(BlockTables::mentions('SELECT * FROM {block_content}'));
	}

	private function basicType(): string
	{
		if (!BlockContentType::load('basic')) {
			BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
			FieldStorageConfig::create([
				'field_name' => 'body',
				'entity_type' => 'block_content',
				'type' => 'text_with_summary',
			])->save();
			FieldConfig::create([
				'field_name' => 'body',
				'entity_type' => 'block_content',
				'bundle' => 'basic',
				'label' => 'Body',
			])->save();
		}
		return 'basic';
	}
}

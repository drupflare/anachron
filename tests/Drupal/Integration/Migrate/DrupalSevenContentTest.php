<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Migrate;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\filter\Entity\FilterFormat;
use Drupal\node\Entity\Node;
use Drupal\user\Entity\User;
use Drupflare\Anachron\Drupal\Migrate\DrupalSevenContent;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;
use ReflectionMethod;

final class DrupalSevenContentTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'node', 'field', 'text', 'filter'];

	private string $file = '';

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('user');
		$this->installEntitySchema('node');
		$this->installSchema('node', ['node_access']);
		$this->installConfig(['user', 'filter']);
	}

	protected function tearDown(): void
	{
		Database::removeConnection('anachron_source');
		is_file($this->file) && unlink($this->file);
		parent::tearDown();
	}

	public function testAccountsContentAndHistoryKeepTheirIds(): void
	{
		$report = (new DrupalSevenContent($this->source()))->run();

		self::assertSame(
			[],
			array_filter(
				$report['skipped'],
				static fn(string $key): bool => !str_starts_with($key, 'filter ') &&
					!str_starts_with($key, 'format '),
				ARRAY_FILTER_USE_KEY,
			),
		);
		$user = User::load(5);
		self::assertSame('writer', $user?->getAccountName());
		self::assertSame('$S$Dhash', $user->getPassword());
		self::assertContains('editor', $user->getRoles());
		self::assertSame(
			[1 => 'anonymous', 2 => 'authenticated', 3 => 'editor'],
			\Drupal::state()->get('anachron.d7_role_ids'),
		);

		$node = Node::load(7);
		self::assertSame('Second title', $node?->getTitle());
		self::assertSame(12, (int) $node->getRevisionId());
		$first = \Drupal::entityTypeManager()->getStorage('node')->loadRevision(11);
		self::assertSame('First title', $first?->label());
	}

	public function testAFormatThatLostAFilterShowsItsMarkupEscaped(): void
	{
		(new DrupalSevenContent($this->source()))->run();

		$filters = FilterFormat::load('rich')?->filters();
		self::assertTrue($filters?->has('filter_html_escape'));
		self::assertTrue($filters->get('filter_html_escape')->status);
	}

	public function testABlockKeepsWhoAndWhereItWasShown(): void
	{
		$visibility = new ReflectionMethod(DrupalSevenContent::class, 'visibility');
		$content = new DrupalSevenContent($this->source());
		$block = (object) ['visibility' => 0, 'pages' => "node/*\r\n<front>"];

		$conditions = $visibility->invoke($content, $block, ['editor']);

		self::assertSame(['editor' => 'editor'], $conditions['user_role']['roles']);
		self::assertSame("/node/*\n<front>", $conditions['request_path']['pages']);
		self::assertTrue($conditions['request_path']['negate']);
		self::assertNull($visibility->invoke($content, $block, [null]));
		self::assertNull(
			$visibility->invoke(
				$content,
				(object) ['visibility' => 2, 'pages' => 'return true;'],
				null,
			),
		);
	}

	private function source(): Connection
	{
		$this->file = (string) tempnam(sys_get_temp_dir(), 'anachron_source_');
		$info = Database::getConnectionInfo('default')['default'];
		$info['database'] = $this->file;
		$info['prefix'] = '';
		Database::removeConnection('anachron_source');
		Database::addConnectionInfo('anachron_source', 'default', $info);
		$source = Database::getConnection('default', 'anachron_source');
		$tables = [
			'role' => [
				['rid' => 1, 'name' => 'anonymous user', 'weight' => 0],
				['rid' => 2, 'name' => 'authenticated user', 'weight' => 1],
				['rid' => 3, 'name' => 'editor', 'weight' => 2],
			],
			'users' => [
				[
					'uid' => 5,
					'name' => 'writer',
					'mail' => 'writer@example.com',
					'pass' => '$S$Dhash',
					'status' => 1,
					'created' => 1,
					'access' => 1,
					'login' => 1,
					'init' => '',
					'timezone' => '',
				],
			],
			'users_roles' => [['uid' => 5, 'rid' => 3]],
			'node_type' => [
				[
					'type' => 'page',
					'name' => 'Page',
					'base' => 'node_content',
					'description' => '',
					'help' => '',
					'disabled' => 0,
				],
			],
			'node' => [
				[
					'nid' => 7,
					'vid' => 12,
					'type' => 'page',
					'language' => 'und',
					'uid' => 5,
					'created' => 100,
				],
			],
			'node_revision' => [
				[
					'nid' => 7,
					'vid' => 11,
					'uid' => 5,
					'title' => 'First title',
					'log' => '',
					'timestamp' => 100,
					'status' => 1,
					'promote' => 0,
					'sticky' => 0,
				],
				[
					'nid' => 7,
					'vid' => 12,
					'uid' => 5,
					'title' => 'Second title',
					'log' => 'edit',
					'timestamp' => 200,
					'status' => 1,
					'promote' => 0,
					'sticky' => 0,
				],
			],
			'filter_format' => [
				['format' => 'rich', 'name' => 'Rich', 'weight' => 0, 'status' => 1],
			],
			'filter' => [
				[
					'format' => 'rich',
					'name' => 'htmlpurifier',
					'weight' => 0,
					'status' => 1,
					'settings' => 'a:0:{}',
				],
			],
		];
		foreach ($tables as $table => $rows) {
			$columns = array_keys($rows[0]);
			$source->query('CREATE TABLE {' . $table . '} (' . implode(', ', $columns) . ')');
			foreach ($rows as $row) {
				$source->insert($table)->fields($row)->execute();
			}
		}
		return $source;
	}
}

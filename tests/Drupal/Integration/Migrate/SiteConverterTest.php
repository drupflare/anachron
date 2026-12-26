<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Migrate;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupflare\Anachron\Drupal\Migrate\SiteConverter;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;
use ReflectionMethod;
use RuntimeException;

final class SiteConverterTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user'];

	private string $file = '';

	protected function tearDown(): void
	{
		Database::removeConnection('anachron_source');
		is_file($this->file) && unlink($this->file);
		parent::tearDown();
	}

	public function testADatabaseThatIsNotDrupalIsRefused(): void
	{
		$source = $this->source();

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('not a Drupal 7 or later database');

		(new SiteConverter($source))->convert();
	}

	public function testADrupalSixDatabaseIsRefused(): void
	{
		$source = $this->source();
		$source->query('CREATE TABLE {system} (name TEXT, schema_version INTEGER)');
		$source
			->insert('system')
			->fields(['name' => 'system', 'schema_version' => 6055])
			->execute();

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('not a Drupal 7 or later database');

		(new SiteConverter($source))->convert();
	}

	public function testReplaceRemovesTheContentTheTargetShipsWith(): void
	{
		$this->installEntitySchema('user');
		$this->enableModules(['node', 'field', 'text', 'filter']);
		$this->installEntitySchema('node');
		$this->installSchema('node', ['node_access']);
		NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
		Node::create(['type' => 'page', 'title' => 'Welcome'])->save();
		$source = $this->source();
		$source->query('CREATE TABLE {system} (name TEXT, schema_version INTEGER, type TEXT)');
		$source
			->insert('system')
			->fields(['name' => 'system', 'schema_version' => 7103, 'type' => 'module'])
			->execute();

		try {
			(new SiteConverter($source))->convert();
			self::fail('a site with content was not refused');
		} catch (RuntimeException $e) {
			self::assertSame('the site is not fresh: node has rows', $e->getMessage());
		}

		(new ReflectionMethod(SiteConverter::class, 'clearContent'))->invoke(
			new SiteConverter($source, true),
		);

		self::assertSame([], Node::loadMultiple());
	}

	private function source(): Connection
	{
		$this->file = (string) tempnam(sys_get_temp_dir(), 'anachron_source_');
		$info = Database::getConnectionInfo('default')['default'];
		$info['database'] = $this->file;
		$info['prefix'] = '';
		Database::addConnectionInfo('anachron_source', 'default', $info);
		return Database::getConnection('default', 'anachron_source');
	}
}

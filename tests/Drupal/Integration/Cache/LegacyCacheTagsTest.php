<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Cache;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Render\HtmlResponse;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheCollector;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheSubscriber;
use Drupflare\Anachron\Drupal\Cache\LegacyTables;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class LegacyCacheTagsTest extends IntegrationTestCase
{
	protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node'];

	public function register(ContainerBuilder $container): void
	{
		parent::register($container);
		$container->register(LegacyCacheCollector::class);
	}

	protected function setUp(): void
	{
		parent::setUp();
		LegacyTables::forget();
		$this->installEntitySchema('user');
		$this->installEntitySchema('node');
		$this->installSchema('system', ['sequences']);
		$this->installConfig(['node']);
		NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
		$this->collector()->reset();
	}

	private function collector(): LegacyCacheCollector
	{
		return $this->container->get(LegacyCacheCollector::class);
	}

	/**
	 * @return list<string>
	 */
	private function tags(): array
	{
		return $this->collector()->metadata()->getCacheTags();
	}

	private function respond(): HtmlResponse
	{
		$response = new HtmlResponse('x');
		(new LegacyCacheSubscriber($this->collector()))->onResponse(
			new ResponseEvent(
				$this->createMock(HttpKernelInterface::class),
				new Request(),
				HttpKernelInterface::MAIN_REQUEST,
				$response,
			),
		);
		return $response;
	}

	public function testAPageThatReadsAVariableIsTaggedAndAWriteInvalidatesIt(): void
	{
		variable_set('legacy_greeting', 'hello');
		$this->collector()->reset();

		self::assertSame('hello', variable_get('legacy_greeting'));
		$response = $this->respond();
		$tags = $response->getCacheableMetadata()->getCacheTags();
		self::assertContains('legacy:var:legacy_greeting', $tags);

		$cache = \Drupal::cache();
		$cache->set('page-x', 'cached html', CacheBackendInterface::CACHE_PERMANENT, $tags);
		self::assertNotFalse($cache->get('page-x'));

		variable_set('legacy_greeting', 'goodbye');
		self::assertFalse($cache->get('page-x'));
	}

	public function testAVariableWrittenElsewhereDoesNotInvalidateThePage(): void
	{
		variable_get('legacy_a');
		$tags = $this->tags();
		\Drupal::cache()->set('page-y', 1, CacheBackendInterface::CACHE_PERMANENT, $tags);

		variable_set('legacy_b', 1);
		self::assertNotFalse(\Drupal::cache()->get('page-y'));
	}

	public function testTheCollectorAddsNoContextAndNoMaxAgeForAPlainRead(): void
	{
		variable_get('legacy_a');

		self::assertSame([], $this->collector()->metadata()->getCacheContexts());
		self::assertSame(-1, $this->collector()->metadata()->getCacheMaxAge());
	}

	public function testTheCacheApiTagsReadsAndInvalidatesOnWrite(): void
	{
		cache_set('item', 'v', 'cache');
		$this->collector()->reset();
		cache_get('item', 'cache');
		$tags = $this->tags();
		self::assertContains('legacy:cache:default:item', $tags);
		\Drupal::cache()->set('page-z', 1, CacheBackendInterface::CACHE_PERMANENT, $tags);

		cache_set('item', 'w', 'cache');
		self::assertFalse(\Drupal::cache()->get('page-z'));
	}

	public function testAWildcardClearInvalidatesTheBin(): void
	{
		cache_get('item', 'cache');
		\Drupal::cache()->set('page-w', 1, CacheBackendInterface::CACHE_PERMANENT, $this->tags());

		cache_clear_all('it', 'cache', true);
		self::assertFalse(\Drupal::cache()->get('page-w'));
	}

	public function testAnEntityLoadAddsTheEntitysOwnTags(): void
	{
		$node = Node::create(['type' => 'page', 'title' => 'First']);
		$node->save();
		$this->collector()->reset();

		node_load($node->id());

		self::assertContains('node:' . $node->id(), $this->tags());
	}

	public function testALegacyTableReadIsTaggedByNameAndItsWriteInvalidatesIt(): void
	{
		\Drupal::database()
			->schema()
			->createTable('legacy_t', [
				'fields' => ['a' => ['type' => 'int']],
			]);
		db_query('SELECT a FROM {legacy_t}')->fetchAll();
		$tags = $this->tags();
		self::assertContains('legacy:table:legacy_t', $tags);
		self::assertSame(-1, $this->collector()->metadata()->getCacheMaxAge());
		\Drupal::cache()->set('page-t', 1, CacheBackendInterface::CACHE_PERMANENT, $tags);

		db_insert('legacy_t')
			->fields(['a' => 1])
			->execute();
		self::assertFalse(\Drupal::cache()->get('page-t'));
	}

	public function testAnInsertTakesAnotherLegacyTablesSelectThroughFrom(): void
	{
		$schema = \Drupal::database()->schema();
		$schema->createTable('legacy_src', ['fields' => ['a' => ['type' => 'int']]]);
		$schema->createTable('legacy_dst', ['fields' => ['a' => ['type' => 'int']]]);
		db_insert('legacy_src')
			->fields(['a' => 7])
			->execute();

		$select = db_select('legacy_src', 's')->fields('s', ['a']);
		db_insert('legacy_dst')->from($select)->execute();

		self::assertSame(['7'], db_query('SELECT a FROM {legacy_dst}')->fetchCol());
	}

	public function testASelectBuilderIsTaggedWithItsJoinedTablesOnExecute(): void
	{
		$select = db_select('node_field_data', 'n');
		$select->innerJoin('users_field_data', 'u', 'u.uid = n.uid');
		$select->addField('n', 'nid');
		self::assertSame([], $this->tags());

		$select->execute()->fetchAll();

		self::assertContains('legacy:table:node_field_data', $this->tags());
		self::assertContains('legacy:table:users_field_data', $this->tags());
		self::assertContains('node_list', $this->tags());
		self::assertContains('user_list', $this->tags());
	}

	public function testUnparseableSqlFallsBackToTheBroadTag(): void
	{
		\Drupal::database()
			->schema()
			->createTable('legacy_u', [
				'fields' => ['a' => ['type' => 'int']],
			]);
		db_query('SELECT a FROM legacy_u')->fetchAll();

		self::assertContains(LegacyCacheCollector::BROAD, $this->tags());
	}

	public function testAReadOfACoreTableMakesThePageUncacheable(): void
	{
		db_query('SELECT * FROM {sequences}')->fetchAll();

		self::assertSame(0, $this->collector()->metadata()->getCacheMaxAge());
	}

	public function testTheCoreTableListIsStoredAndReadBackAfterAForget(): void
	{
		db_query('SELECT * FROM {sequences}')->fetchAll();
		$stored = \Drupal::keyValue('anachron.schema')->get('core_tables');

		self::assertGreaterThan(0, $stored['chunks']);

		LegacyTables::forget();
		$this->collector()->reset();
		db_query('SELECT * FROM {sequences}')->fetchAll();

		self::assertSame($stored, \Drupal::keyValue('anachron.schema')->get('core_tables'));
		self::assertSame(0, $this->collector()->metadata()->getCacheMaxAge());
	}

	public function testADrupalSevenBinNameReachesTheDrupalElevenService(): void
	{
		cache_set('k', 'v', 'cache_bootstrap');

		self::assertSame('v', \Drupal::cache('bootstrap')->get('k')->data);
		self::assertSame('v', cache_get('k', 'cache_bootstrap')->data);
	}

	public function testATemporaryItemSurvivesUntilTheNextGeneralClear(): void
	{
		cache_set('t', 'v', 'cache_bootstrap', CACHE_TEMPORARY);
		cache_set('p', 'v', 'cache_bootstrap', CACHE_PERMANENT);

		self::assertSame('v', cache_get('t', 'cache_bootstrap')->data);
		cache_clear_all();
		self::assertFalse(cache_get('t', 'cache_bootstrap'));
		self::assertSame('v', cache_get('p', 'cache_bootstrap')->data);
	}

	public function testABinWithNoServiceGetsADatabaseBackendOverItsTable(): void
	{
		cache_set('k', ['a' => 1], 'cache_features');

		self::assertSame(['a' => 1], cache_get('k', 'cache_features')->data);
		self::assertTrue(\Drupal::database()->schema()->tableExists('cache_features'));
		cache_clear_all('*', 'cache_features', true);
		self::assertFalse(cache_get('k', 'cache_features'));
	}

	public function testUserDependentAccessAddsAContext(): void
	{
		user_access('administer nodes');

		self::assertContains(
			'user.permissions',
			$this->collector()->metadata()->getCacheContexts(),
		);
	}
}

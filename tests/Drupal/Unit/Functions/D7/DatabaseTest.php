<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Functions\D7;

use Drupal;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\Query\Insert;
use Drupal\Core\Database\ReplicaKillSwitch;
use Drupal\Core\Database\Schema;
use Drupal\Core\Database\SupportsTemporaryTablesInterface;
use Drupflare\Anachron\Drupal\DB;
use Drupflare\Anachron\Drupal\Render\LegacyPageState;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

require_once __DIR__ . '/../../../../../src/Drupal/functions/ranked.php';
require_once __DIR__ . '/../../../../../src/Drupal/constants/file.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/form.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/variable.php';
require_once __DIR__ . '/../../../../../src/Drupal/functions/theme.php';

final class DatabaseTest extends TestCase
{
	/**
	 * @var array<string, mixed>
	 */
	private array $server = [];

	private ?Request $request = null;

	protected function setUp(): void
	{
		$this->server = $_SERVER;
		$this->container([]);
	}

	protected function tearDown(): void
	{
		$this->tearDownTailCoreA();
		$this->tearDownTailCoreB();
	}

	public function testTemporaryQueryUsesTheDriverWhenItSupportsTemporaryTables(): void
	{
		$connection = $this->createMock(TempTableConnection::class);
		$connection
			->expects($this->once())
			->method('queryTemporary')
			->with('SELECT 1', [], [])
			->willReturn('db_temporary_driver');

		$this->assertSame('db_temporary_driver', DB::temporary($connection, 'SELECT 1', [], []));
	}

	public function testTemporaryQueryCreatesANormalTableWhenTheDriverHasNoTemporaryTables(): void
	{
		$sql = '';
		$args = [];
		$connection = $this->createMock(Connection::class);
		$connection->method('schema')->willReturn($this->createMock(Schema::class));
		$connection
			->expects($this->once())
			->method('query')
			->willReturnCallback(function (string $query, array $queryArgs) use (&$sql, &$args) {
				$sql = $query;
				$args = $queryArgs;
				return null;
			});
		$query = 'SELECT id FROM {node} WHERE nid IN (:nids)';

		$name = DB::temporary($connection, $query, [':nids' => [1, 2]], []);

		$this->assertMatchesRegularExpression('/^db_temporary_[0-9a-f]{24}$/', $name);
		$this->assertSame(
			'CREATE TABLE {' . $name . '} AS SELECT id FROM {node} WHERE nid IN (:nids[])',
			$sql,
		);
		$this->assertSame([':nids[]' => [1, 2]], $args);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testDbIgnoreSlaveTriggersTheKillSwitchOnceWithAReplica(): void
	{
		$this->useConnectionInfo([
			'default' => [
				'default' => ['driver' => 'sqlite'],
				'replica' => ['driver' => 'sqlite'],
			],
		]);
		$killSwitch = $this->createMock(ReplicaKillSwitch::class);
		$killSwitch->expects(self::once())->method('trigger');
		$this->useKillSwitch($killSwitch);

		db_ignore_slave();

		self::assertSame(['default' => ['replica' => true]], $this->ignoredTargets());
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testDbIgnoreSlaveOnASingleDatabaseSiteIgnoresNoTarget(): void
	{
		$this->useConnectionInfo(['default' => ['default' => ['driver' => 'sqlite']]]);
		$killSwitch = $this->createMock(ReplicaKillSwitch::class);
		$killSwitch->expects(self::once())->method('trigger');
		$this->useKillSwitch($killSwitch);

		db_ignore_slave();

		self::assertSame([], $this->ignoredTargets());
	}

	public function testNextIdReturnsTheSerialValue(): void
	{
		$insert = $this->createMock(Insert::class);
		$insert
			->expects($this->once())
			->method('useDefaults')
			->with(['value'])
			->willReturnSelf();
		$insert->expects($this->once())->method('execute')->willReturn(7);
		$this->useConnection($this->connection(tableExists: true, inserts: [$insert]));

		$this->assertSame(7, db_next_id());
	}

	public function testNextIdPushesPastAnExistingId(): void
	{
		$first = $this->createMock(Insert::class);
		$first->method('useDefaults')->willReturnSelf();
		$first->method('execute')->willReturn(7);
		$second = $this->createMock(Insert::class);
		$second
			->expects($this->once())
			->method('fields')
			->with(['value' => 11])
			->willReturnSelf();
		$second->expects($this->once())->method('execute')->willReturn(11);
		$this->useConnection($this->connection(tableExists: true, inserts: [$first, $second]));

		$this->assertSame(11, db_next_id(10));
	}

	public function testNextIdLeavesAnOlderExistingIdAlone(): void
	{
		$insert = $this->createMock(Insert::class);
		$insert->method('useDefaults')->willReturnSelf();
		$insert->expects($this->once())->method('execute')->willReturn(7);
		$this->useConnection($this->connection(tableExists: true, inserts: [$insert]));

		$this->assertSame(7, db_next_id(6));
	}

	public function testNextIdCreatesTheSequencesTableOnFirstUse(): void
	{
		$schema = $this->createMock(Schema::class);
		$schema
			->expects($this->once())
			->method('createTable')
			->with(
				'sequences',
				$this->callback(
					fn(array $spec): bool => $spec['fields']['value']['type'] === 'serial' &&
						$spec['primary key'] === ['value'],
				),
			);
		$insert = $this->createMock(Insert::class);
		$insert->method('useDefaults')->willReturnSelf();
		$insert->method('execute')->willReturn(1);
		$this->useConnection($this->connection(schema: $schema, inserts: [$insert]));

		$this->assertSame(1, db_next_id());
	}

	public function testDbSetActiveReturnsThePreviousKey(): void
	{
		$property = new \ReflectionProperty(Database::class, 'databaseInfo');
		$original = $property->getValue();
		$property->setValue(null, ['default' => ['default' => []], 'other' => ['default' => []]]);
		try {
			self::assertSame('default', db_set_active('other'));
			self::assertSame('other', db_set_active('default'));
		} finally {
			$property->setValue(null, $original);
		}
	}

	public function testDbGetUsesTheKeyOptionAndRemovesIt(): void
	{
		$info = new \ReflectionProperty(Database::class, 'databaseInfo');
		$connections = new \ReflectionProperty(Database::class, 'connections');
		$originalInfo = $info->getValue();
		$originalConnections = $connections->getValue();
		$other = $this->createMock(Connection::class);
		$info->setValue(null, ['default' => ['default' => []], 'other' => ['default' => []]]);
		$connections->setValue(null, ['other' => ['default' => $other]]);
		try {
			$options = ['key' => 'other', 'target' => 'default', 'fetch' => 1];
			self::assertSame($other, DB::get($options));
			self::assertSame(['fetch' => 1], $options);
		} finally {
			$info->setValue(null, $originalInfo);
			$connections->setValue(null, $originalConnections);
		}
	}

	public function testDbEscapeTableDelegatesToTheConnection(): void
	{
		$database = $this->createMock(Connection::class);
		$database->expects($this->once())->method('escapeTable')->with('node')->willReturn('node');
		$this->useServices(['database' => $database]);

		$this->assertSame('node', db_escape_table('node'));
	}

	/**
	 * @param array<string, array<string, array<string, string>>> $info
	 */
	private function useConnectionInfo(array $info): void
	{
		$property = new \ReflectionProperty(Database::class, 'databaseInfo');
		$property->setValue(null, $info);
	}

	private function ignoredTargets(): array
	{
		return (new \ReflectionProperty(Database::class, 'ignoreTargets'))->getValue(null);
	}

	private function useKillSwitch(ReplicaKillSwitch $killSwitch): void
	{
		$container = new ContainerBuilder();
		$container->set('database.replica_kill_switch', $killSwitch);
		\Drupal::setContainer($container);
	}

	/**
	 * @param array<int, Insert> $inserts
	 */
	private function connection(
		bool $tableExists = false,
		array $inserts = [],
		?Schema $schema = null,
	): Connection {
		$schema ??= $this->createMock(Schema::class);
		$schema->method('tableExists')->willReturn($tableExists);
		$connection = $this->createMock(Connection::class);
		$connection->method('schema')->willReturn($schema);
		$connection
			->expects($this->exactly(count($inserts)))
			->method('insert')
			->with('sequences')
			->willReturnOnConsecutiveCalls(...$inserts);
		return $connection;
	}

	private function useConnection(Connection $connection): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with('database')->willReturn($connection);
		\Drupal::setContainer($container);
	}

	protected function tearDownTailCoreA(): void
	{
		$_SERVER = $this->server;
		drupal_save_session(true);
		LegacyPageState::reset();
		unset(
			$GLOBALS['timers'],
			$_GET['order'],
			$_GET['sort'],
			$_GET['q'],
			$_GET['page'],
			$_POST['form_build_id'],
		);
	}

	/**
	 * @param array<string, object> $services
	 */
	private function container(array $services): void
	{
		$this->request ??= Request::create('/');
		$requestStack = new RequestStack();
		$requestStack->push($this->request);
		$services += [
			'request_stack' => $requestStack,
			'state' => new class {
				public function get($name, $default = null)
				{
					return $default;
				}
			},
			'config.factory' => new class {
				public function get($name)
				{
					return new class {
						public function get($key)
						{
							return null;
						}
					};
				}
			},
		];
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id] ?? null);
		Drupal::setContainer($container);
	}

	protected function tearDownTailCoreB(): void
	{
		\Drupal::unsetContainer();
		parent::tearDown();
	}

	/**
	 * @param array<string, object> $services
	 */
	private function useServices(array $services): void
	{
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn($id) => array_key_exists($id, $services));
		$container->method('get')->willReturnCallback(fn($id) => $services[$id]);
		\Drupal::setContainer($container);
	}
}

abstract class TempTableConnection extends Connection implements SupportsTemporaryTablesInterface {}

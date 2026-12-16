<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Integration\Functions;

use Drupal\filter\Entity\FilterFormat;
use Drupal\path_alias\Entity\PathAlias;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Tests\Drupal\Integration\IntegrationTestCase;

final class KickstartFunctionsTest extends IntegrationTestCase
{
	/**
	 * @var string[]
	 */
	protected static $modules = ['system', 'user', 'field', 'filter', 'path_alias'];

	protected function setUp(): void
	{
		parent::setUp();
		$this->installEntitySchema('path_alias');
		$this->container
			->get('database')
			->schema()
			->createTable('sessions', [
				'fields' => [
					'uid' => ['type' => 'int', 'unsigned' => true, 'not null' => true],
					'sid' => ['type' => 'varchar_ascii', 'length' => 128, 'not null' => true],
					'hostname' => ['type' => 'varchar_ascii', 'length' => 128, 'not null' => true],
					'timestamp' => ['type' => 'int', 'not null' => true, 'default' => 0],
					'session' => ['type' => 'blob', 'size' => 'big'],
				],
				'primary key' => ['sid'],
			]);
	}

	protected function tearDown(): void
	{
		drupal_save_session(true);
		parent::tearDown();
	}

	public function testDbEscapeFieldKeepsLettersDigitsUnderscoresAndDots(): void
	{
		self::assertSame('abc_1.d', db_escape_field('a b;c_1.d'));
	}

	public function testCountryGetListReturnsNamesByCode(): void
	{
		$countries = country_get_list();

		self::assertSame('United States', $countries['US']);
		self::assertContainsOnly('string', $countries);
	}

	public function testUserValidateMailAnswersAMessageOrNothing(): void
	{
		self::assertStringContainsString('must enter', (string) user_validate_mail(''));
		self::assertStringContainsString('not valid', (string) user_validate_mail('nobody'));
		self::assertNull(user_validate_mail('someone@example.com'));
	}

	public function testModuleLoadAllKeepsTheFlagAndLoadsIncludes(): void
	{
		self::assertTrue(module_load_all());
		self::assertFalse(module_load_all(true));
		self::assertFalse(module_load_all(null));
		self::assertTrue(module_load_all(false));

		module_load_all_includes('install');
		self::assertTrue(
			(bool) preg_grep('#/modules/system/system\.install$#', get_included_files()),
		);
	}

	public function testDrupalLookupPathFindsAliasesAndSources(): void
	{
		PathAlias::create(['path' => '/node/1', 'alias' => '/about', 'langcode' => 'und'])->save();

		$this->container->get('state')->set('router.path_roots', ['node']);
		$this->container->get('path_alias.prefix_list')->clear();
		self::assertSame('about', drupal_lookup_path('alias', 'node/1'));
		self::assertFalse(drupal_lookup_path('alias', 'node/9'));
		self::assertSame('node/1', drupal_lookup_path('source', 'about'));
		self::assertFalse(drupal_lookup_path('source', 'nowhere'));
		self::assertFalse(drupal_lookup_path('wipe'));
	}

	public function testDrupalSessionDestroyUidDeletesOnlyThatUsersSessions(): void
	{
		$database = $this->container->get('database');
		foreach ([5 => 'a', 6 => 'b'] as $uid => $sid) {
			$database
				->insert('sessions')
				->fields([
					'uid' => $uid,
					'sid' => $sid,
					'hostname' => '127.0.0.1',
					'timestamp' => 1,
					'session' => '',
				])
				->execute();
		}

		drupal_session_destroy_uid(5);

		self::assertSame(
			['b'],
			$database
				->select('sessions', 's')
				->fields('s', ['sid'])
				->execute()
				->fetchCol(),
		);
	}

	public function testDrupalSessionDestroyUidDoesNothingWhenSavingIsOff(): void
	{
		$database = $this->container->get('database');
		$database
			->insert('sessions')
			->fields([
				'uid' => 5,
				'sid' => 'a',
				'hostname' => '',
				'timestamp' => 1,
				'session' => '',
			])
			->execute();
		drupal_save_session(false);

		drupal_session_destroy_uid(5);

		self::assertSame(
			1,
			(int) $database->select('sessions', 's')->countQuery()->execute()->fetchField(),
		);
	}

	public function testFilterFormatExistsCountsADisabledFormat(): void
	{
		FilterFormat::create(['format' => 'basic', 'name' => 'Basic', 'status' => false])->save();

		self::assertTrue(filter_format_exists('basic'));
		self::assertFalse(filter_format_exists('missing'));
	}

	public function testFieldSyncFieldStatusRecordsThatNothingIsRefreshed(): void
	{
		CompatibilityRecord::reset();

		field_sync_field_status();

		self::assertArrayHasKey(
			'field_sync_field_status()',
			array_column(CompatibilityRecord::all(), 'detail', 'shim'),
		);
	}
}

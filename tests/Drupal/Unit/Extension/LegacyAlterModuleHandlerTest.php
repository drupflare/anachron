<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\DependencyInjection\ClassResolver;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Hook\ImplementationList;
use Drupal\Core\Path\CurrentPathStack;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Utility\CallableResolver;
use Drupflare\Anachron\Drupal\Extension\LegacyAlterModuleHandler;
use Drupflare\Anachron\Drupal\Switches;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class LegacyAlterModuleHandlerTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$base = sys_get_temp_dir() . '/anachron-handler-test-' . bin2hex(random_bytes(4));
		mkdir($base . '/modules/anachron_views', 0777, true);
		$this->root = (string) realpath($base);
		file_put_contents(
			$this->root . '/modules/anachron_views/anachron_views.info.yml',
			"name: Views\ntype: module\n",
		);
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['conf'][Switches::RENAME_CORE_COLLISIONS]);
		foreach (
			array_merge(
				glob($this->root . '/modules/*/*') ?: [],
				glob($this->root . '/*.module') ?: [],
			)
			as $file
		) {
			unlink($file);
		}
		foreach (glob($this->root . '/modules/*') ?: [] as $directory) {
			rmdir($directory);
		}
		rmdir($this->root . '/modules');
		rmdir($this->root);
	}

	public function testAModuleFileNotYetIncludedIsLoadedBeforeItsHookIsResolved(): void
	{
		$function = 'anachron_legacy_anachron_unloaded_hook';
		mkdir($this->root . '/modules/anachron_legacy', 0777, true);
		file_put_contents(
			$this->root . '/modules/anachron_legacy/anachron_legacy.info.yml',
			"name: Legacy\ntype: module\n",
		);
		file_put_contents(
			$this->root . '/modules/anachron_legacy/anachron_legacy.module',
			"<?php\nfunction $function() {}\n",
		);
		$list = $this->list('anachron_unloaded_hook', 'anachron_legacy', [
			$function => 'anachron_legacy',
		]);
		self::assertSame(['anachron_legacy'], $list->modules);
		self::assertSame([$function], $list->listeners);
	}

	public function testAKeptImplementationInsideTheAliasedModuleIsListedUnderItsAlias(): void
	{
		$this->module('views_anachron_fixture_hook', 'anachron_views');
		$GLOBALS['conf'][Switches::RENAME_CORE_COLLISIONS] = true;
		$list = $this->list('anachron_fixture_hook');
		self::assertSame(['anachron_views'], $list->modules);
		self::assertSame(['views_anachron_fixture_hook'], $list->listeners);
	}

	public function testNothingChangesWhileTheSwitchIsOff(): void
	{
		$this->module('views_anachron_off_hook', 'anachron_views');
		self::assertSame([], $this->list('anachron_off_hook')->modules);
	}

	public function testAFunctionDeclaredOutsideTheModuleIsNeverListed(): void
	{
		$elsewhere = $this->root . '/elsewhere.module';
		file_put_contents($elsewhere, "<?php\nfunction views_anachron_other_hook() {}\n");
		require_once $elsewhere;
		$GLOBALS['conf'][Switches::RENAME_CORE_COLLISIONS] = true;
		self::assertSame([], $this->list('anachron_other_hook')->modules);
	}

	public function testAFormatterAlterReadsTheDrupalSevenFieldTypesKey(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_field_formatter_info_alter(array &\$info) {\n" .
				"\tforeach (\$info as &\$formatter) {\n" .
				"\t\t\$formatter['seen'] = in_array('image', \$formatter['field types']);\n" .
				"\t}\n}\n",
		);
		require_once $file;
		$info = [
			'image' => ['field_types' => ['retrofit_field:image']],
			'string' => ['field_types' => ['string']],
		];
		$this->handler('field_formatter_info_alter', [
			'anachron_views_field_formatter_info_alter' => 'anachron_views',
		])->alter('field_formatter_info', $info);

		self::assertTrue($info['image']['seen']);
		self::assertFalse($info['string']['seen']);
		self::assertArrayNotHasKey('field types', $info['image']);
	}

	public function testAGenericEntityHookGetsTheEntityTypeAsItsSecondArgument(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_entity_presave(\$entity, \$type) {\n" .
				"\t\$GLOBALS['anachron_presave_type'] = \$type;\n}\n",
		);
		require_once $file;
		$entity = $this->createStub(EntityInterface::class);
		$entity->method('getEntityTypeId')->willReturn('node');

		$this->handler('entity_presave', [
			'anachron_views_entity_presave' => 'anachron_views',
		])->invokeAll('entity_presave', [$entity]);

		self::assertSame('node', $GLOBALS['anachron_presave_type']);
	}

	public function testAnImplementationTypedForADrupalElevenEntityIsSkippedForALegacyObject(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_entity_insert(\\Drupal\\Core\\Entity\\EntityInterface \$entity) {\n" .
				"\t\$GLOBALS['anachron_typed_calls'] = (\$GLOBALS['anachron_typed_calls'] ?? 0) + 1;\n}\n",
		);
		require_once $file;
		unset($GLOBALS['anachron_typed_calls']);
		$handler = $this->handler('entity_insert', [
			'anachron_views_entity_insert' => 'anachron_views',
		]);

		$handler->invokeAll('entity_insert', [(object) ['id' => 1], 'search_api_index']);
		self::assertArrayNotHasKey('anachron_typed_calls', $GLOBALS);

		$entity = $this->createStub(EntityInterface::class);
		$handler->invokeAll('entity_insert', [$entity]);
		self::assertSame(1, $GLOBALS['anachron_typed_calls']);
	}

	public function testAHelpHookGetsTheDrupalSevenPathAndArgumentList(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_help(\$path, array \$arg = []) {\n" .
				"\treturn \$path . '|' . implode(',', \$arg);\n}\n",
		);
		require_once $file;
		$current = $this->createStub(CurrentPathStack::class);
		$current->method('getPath')->willReturn('/admin/help/node');
		$container = new ContainerBuilder();
		$container->set('path.current', $current);
		\Drupal::setContainer($container);

		$result = $this->handler('help', ['anachron_views_help' => 'anachron_views'])->invokeAll(
			'help',
			['help.page.node', $this->createStub(RouteMatchInterface::class)],
		);

		self::assertSame(['admin/help#node|admin,help,node'], $result);
	}

	public function testARebuildFunctionOfADrupalSevenModuleIsNotCalledAsAHook(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_rebuild() {\n\t\$GLOBALS['anachron_rebuild_calls'] = " .
				"(\$GLOBALS['anachron_rebuild_calls'] ?? 0) + 1;\n}\n",
		);
		require_once $file;
		unset($GLOBALS['anachron_rebuild_calls']);
		$handler = $this->handler('rebuild', ['anachron_views_rebuild' => 'anachron_views']);

		$handler->invokeAll('rebuild');
		self::assertSame(1, $GLOBALS['anachron_rebuild_calls']);

		file_put_contents(
			$this->root . '/modules/anachron_views/anachron_views.info',
			"name = Views\n",
		);
		unset($GLOBALS['anachron_rebuild_calls']);
		$handler->invokeAll('rebuild');
		self::assertArrayNotHasKey('anachron_rebuild_calls', $GLOBALS);
	}

	public function testARebuildFunctionThatThrowsDoesNotStopTheHook(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_throwing_rebuild() {\n\tarray_keys(false);\n}\n",
		);
		require_once $file;

		$this->handler('rebuild', ['anachron_throwing_rebuild' => 'anachron_views'])->invokeAll(
			'rebuild',
		);

		$this->addToAssertionCount(1);
	}

	private function module(string $function, string $module): void
	{
		$file = $this->root . "/modules/$module/$module.module";
		file_put_contents($file, "<?php\nfunction $function() {}\n");
		require_once $file;
	}

	/**
	 * Reads a hook's implementation list through the handler's protected method.
	 */
	private function list(
		string $hook,
		string $module = 'anachron_views',
		array $implementations = [],
	): ImplementationList {
		$handler = $this->handler($hook, $implementations, $module);
		$method = new \ReflectionMethod($handler, 'getHookImplementationList');
		return $method->invoke($handler, $hook);
	}

	private function handler(
		string $hook,
		array $implementations,
		string $module = 'anachron_views',
	): LegacyAlterModuleHandler {
		$cache = $this->createStub(CacheBackendInterface::class);
		$cache
			->method('get')
			->willReturn((object) ['data' => ['hook_list' => [$hook => $implementations]]]);
		return new LegacyAlterModuleHandler(
			$this->root,
			[
				$module => [
					'type' => 'module',
					'pathname' => "modules/$module/$module.info.yml",
					'filename' => "$module.info.yml",
				],
			],
			$this->createStub(KeyValueFactoryInterface::class),
			new CallableResolver(new ClassResolver($this->createStub(ContainerInterface::class))),
			$cache,
		);
	}
}

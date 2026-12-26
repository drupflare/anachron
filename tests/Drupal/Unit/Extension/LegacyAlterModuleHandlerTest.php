<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupal\Core\Block\BlockBase;
use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Database\Query\Select;
use Drupal\Core\DependencyInjection\ClassResolver;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\InfoParserInterface;
use Drupal\Core\Hook\ImplementationList;
use Drupal\Core\Path\CurrentPathStack;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Utility\CallableResolver;
use Drupal\views\Entity\View;
use Drupal\views\ViewExecutable;
use Drupflare\Anachron\Drupal\Extension\LegacyAlterModuleHandler;
use Drupflare\Anachron\Tests\Drupal\Utils\CoreFieldHookStub;
use Drupflare\Anachron\Tests\Drupal\Utils\LoadsViewsTrait;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class LegacyAlterModuleHandlerTest extends TestCase
{
	use LoadsViewsTrait;

	private string $root;

	protected function setUp(): void
	{
		self::loadViews();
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
		\Drupal::unsetContainer();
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
		$list = $this->list('anachron_fixture_hook');
		self::assertSame(['anachron_views'], $list->modules);
		self::assertSame(['views_anachron_fixture_hook'], $list->listeners);
	}

	public function testGetImplementationsListsTheModulesThatImplementAHook(): void
	{
		$function = 'anachron_legacy_anachron_listed_hook';
		mkdir($this->root . '/modules/anachron_legacy', 0777, true);
		file_put_contents(
			$this->root . '/modules/anachron_legacy/anachron_legacy.info.yml',
			"name: Legacy\ntype: module\n",
		);
		file_put_contents(
			$this->root . '/modules/anachron_legacy/anachron_legacy.module',
			"<?php\nfunction $function() {}\n",
		);
		$handler = $this->handler(
			'anachron_listed_hook',
			[$function => 'anachron_legacy'],
			'anachron_legacy',
		);

		self::assertSame(['anachron_legacy'], $handler->getImplementations('anachron_listed_hook'));
	}

	public function testAHookBothCoreAndALegacyFileImplementForOneModuleRunsTheOneForItsCaller(): void
	{
		$function = 'anachron_views_anachron_field_hook';
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction $function(array &\$data, \$field) {\n\t\$data[] = 'legacy';\n}\n",
		);
		require_once $file;
		$handler = $this->handler('anachron_field_hook', [
			$function => 'anachron_views',
			CoreFieldHookStub::class . '::alter' => 'anachron_views',
		]);

		$data = [];
		$handler->invoke('anachron_views', 'anachron_field_hook', [&$data, new \stdClass()]);
		self::assertSame(['core'], $data);

		$data = [];
		$handler->invoke('anachron_views', 'anachron_field_hook', [&$data, ['field_name' => 'x']]);
		self::assertSame(['legacy'], $data);
	}

	public function testNothingChangesWhileTheAliasIsNotInstalled(): void
	{
		$this->module('views_anachron_off_hook', 'anachron_views');
		mkdir($this->root . '/modules/views', 0777, true);
		file_put_contents(
			$this->root . '/modules/views/views.info.yml',
			"name: Views\ntype: module\n",
		);
		self::assertSame([], $this->list('anachron_off_hook', 'views')->modules);
	}

	public function testAFunctionDeclaredOutsideTheModuleIsNeverListed(): void
	{
		$elsewhere = $this->root . '/elsewhere.module';
		file_put_contents($elsewhere, "<?php\nfunction views_anachron_other_hook() {}\n");
		require_once $elsewhere;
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

	public function testAFieldInfoAlterAddsToSettingsThatCoreDefinitionsDoNotList(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_field_info_alter(array &\$info) {\n" .
				"\tforeach (['file', 'image'] as \$type) {\n" .
				"\t\tif (isset(\$info[\$type])) {\n" .
				"\t\t\t\$info[\$type]['instance_settings'] += ['resup' => 0];\n" .
				"\t\t\t\$info[\$type]['seen'] = \$info[\$type]['instance_settings']['resup'];\n" .
				"\t\t}\n\t}\n}\n",
		);
		require_once $file;
		$info = ['file' => ['label' => 'File'], 'string' => ['label' => 'Text']];
		$this->handler('field_info_alter', [
			'anachron_views_field_info_alter' => 'anachron_views',
		])->alter('field_info', $info);

		self::assertSame(0, $info['file']['seen']);
		self::assertArrayNotHasKey('instance_settings', $info['file']);
		self::assertArrayNotHasKey('settings', $info['file']);
	}

	public function testTheModulesFormGivesEveryRowTheLinksKeyDrupalSevenAlwaysSet(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_form_system_modules_alter(&\$form, &\$form_state) {\n" .
				"\t\$form['seen'] = \$form['modules']['Core']['node']['links'];\n}\n",
		);
		require_once $file;
		$form = [
			'modules' => [
				'#tree' => true,
				'Core' => [
					'#type' => 'details',
					'node' => ['name' => ['#markup' => 'Node']],
					'user' => ['links' => ['help' => ['#title' => 'Help']]],
				],
			],
		];
		$state = [];
		$this->handler('form_system_modules_alter', [
			'anachron_views_form_system_modules_alter' => 'anachron_views',
		])->alter(['form_system_modules', 'form'], $form, $state);

		self::assertSame([], $form['seen']);
		self::assertSame(
			['help' => ['#title' => 'Help']],
			$form['modules']['Core']['user']['links'],
		);
		self::assertSame('details', $form['modules']['Core']['#type']);
		self::assertArrayNotHasKey('links', $form['modules']['Core']);
		self::assertArrayNotHasKey('links', $form['modules']);
	}

	public function testADrupalSevenViewsHookReadsTheViewNameAndStillWritesItsArguments(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_views_pre_view(&\$view, &\$display_id, array &\$args) {\n" .
				"\t\$GLOBALS['anachron_view_seen'] = [\$view->name, \$view->base_table];\n" .
				"\t\$args[] = 'added';\n}\n",
		);
		require_once $file;
		$storage = $this->createStub(View::class);
		$storage->method('id')->willReturn('widgets');
		$storage
			->method('get')
			->willReturnCallback(
				static fn(string $key): mixed => $key === 'base_table' ? 'node_field_data' : null,
			);
		$view = $this->createStub(ViewExecutable::class);
		$view->storage = $storage;
		$args = ['one'];

		$this->handler('views_pre_view', [
			'anachron_views_views_pre_view' => 'anachron_views',
		])->invokeAll('views_pre_view', [$view, 'default', &$args]);

		self::assertSame(['widgets', 'node_field_data'], $GLOBALS['anachron_view_seen']);
		self::assertSame(['one', 'added'], $args);
	}

	public function testAViewsHookTypedForADrupalElevenViewIsSkippedForALegacyView(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_views_query_substitutions(\\Drupal\\views\\ViewExecutable \$view) {\n" .
				"\t\$GLOBALS['anachron_typed_view_calls'] = (\$GLOBALS['anachron_typed_view_calls'] ?? 0) + 1;\n" .
				"\treturn ['***TYPED***' => 1];\n}\n",
		);
		require_once $file;
		unset($GLOBALS['anachron_typed_view_calls']);
		$handler = $this->handler('views_query_substitutions', [
			'anachron_views_views_query_substitutions' => 'anachron_views',
		]);

		self::assertSame(
			[],
			$handler->invokeAll('views_query_substitutions', [(object) ['name' => 'widgets']]),
		);
		self::assertArrayNotHasKey('anachron_typed_view_calls', $GLOBALS);

		$view = $this->createStub(ViewExecutable::class);
		self::assertSame(
			['***TYPED***' => 1],
			$handler->invokeAll('views_query_substitutions', [$view]),
		);
		self::assertSame(1, $GLOBALS['anachron_typed_view_calls']);
	}

	public function testACoreViewPreprocessSkipsADrupalSevenViewAndADrupalSevenModuleStillRuns(): void
	{
		file_put_contents(
			$this->root . '/modules/anachron_views/anachron_views.info',
			"name = Views\ncore = 7.x\n",
		);
		$legacy = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$legacy,
			"<?php\nfunction anachron_views_preprocess_views_view(&\$variables) {\n" .
				"\t\$GLOBALS['anachron_preview_legacy'] = (\$GLOBALS['anachron_preview_legacy'] ?? 0) + 1;\n}\n",
		);
		require_once $legacy;
		mkdir($this->root . '/modules/views_ui', 0777, true);
		file_put_contents(
			$this->root . '/modules/views_ui/views_ui.info.yml',
			"name: Views UI\ntype: module\n",
		);
		$core = $this->root . '/modules/views_ui/views_ui.module';
		file_put_contents(
			$core,
			"<?php\nfunction views_ui_preprocess_views_view(&\$variables) {\n" .
				"\t\$GLOBALS['anachron_preview_core'] = (\$GLOBALS['anachron_preview_core'] ?? 0) + 1;\n}\n",
		);
		require_once $core;
		unset($GLOBALS['anachron_preview_legacy'], $GLOBALS['anachron_preview_core']);
		$handler = $this->handlerFor(
			'preprocess_views_view',
			[
				'anachron_views_preprocess_views_view' => 'anachron_views',
				'views_ui_preprocess_views_view' => 'views_ui',
			],
			['anachron_views', 'views_ui'],
		);

		$handler->invoke('anachron_views', 'preprocess_views_view', [
			['view' => (object) ['live_preview' => true]],
		]);
		$handler->invoke('views_ui', 'preprocess_views_view', [
			['view' => (object) ['live_preview' => true]],
		]);
		self::assertSame(1, $GLOBALS['anachron_preview_legacy']);
		self::assertArrayNotHasKey('anachron_preview_core', $GLOBALS);

		$view = $this->createStub(ViewExecutable::class);
		$handler->invoke('anachron_views', 'preprocess_views_view', [['view' => $view]]);
		$handler->invoke('views_ui', 'preprocess_views_view', [['view' => $view]]);
		self::assertSame(2, $GLOBALS['anachron_preview_legacy']);
		self::assertSame(1, $GLOBALS['anachron_preview_core']);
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

	public function testALaterViewHookIsSkippedWhenDrupalSevenViewsItsOwnEntityType(): void
	{
		$seen = [];
		$listener = static function (array &$build, EntityInterface $entity) use (&$seen): void {
			$seen[] = $entity;
		};
		$handler = $this->handler('entity_view', []);
		$wrap = (new \ReflectionMethod($handler, 'withEntityViewArguments'))->invoke(
			null,
			$listener,
			true,
		);

		$entity = (object) ['order_id' => 1];
		$type = 'commerce_order';
		$wrap($entity, $type);

		self::assertSame([], $seen);
	}

	public function testADrupalSevenBlockViewAlterGetsAnObjectWithModuleAndDelta(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$this->root . '/modules/anachron_views/anachron_views.info',
			"name = Views\n",
		);
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_block_view_alter(&\$data, \$block) {\n" .
				"\t\$GLOBALS['anachron_block_seen'] = [\$block->module, \$block->delta, \$block->title];\n" .
				"\t\$data['touched'] = true;\n}\n",
		);
		require_once $file;
		$data = [];
		$plugin = $this->blockPlugin();

		$this->handler('block_view_alter', [
			'anachron_views_block_view_alter' => 'anachron_views',
		])->alter('block_view', $data, $plugin);

		self::assertSame(['menu_block', 'main-menu', 'Main menu'], $GLOBALS['anachron_block_seen']);
		self::assertTrue($data['touched']);
	}

	public function testADrupalSevenEntityQueryAlterIsSkippedForACoreQuery(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$this->root . '/modules/anachron_views/anachron_views.info',
			"name = Views\n",
		);
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_entity_query_alter(EntityFieldQuery \$query) {\n" .
				"\t\$query->altered = true;\n}\n",
		);
		require_once $file;
		$query = new \stdClass();

		$this->handler('entity_query_alter', [
			'anachron_views_entity_query_alter' => 'anachron_views',
		])->alter('entity_query', $query);

		self::assertSame([], (array) $query);
	}

	public function testAConvertedModuleWithNoInfoFileGetsTheBlockObject(): void
	{
		$GLOBALS['anachron_converted_block'] = null;
		mkdir($this->root . '/modules/anachron_converted');
		file_put_contents(
			$this->root . '/modules/anachron_converted/anachron_converted.info.yml',
			"name: Converted\ntype: module\n",
		);
		$file = $this->root . '/modules/anachron_converted/anachron_converted.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_converted_block_view_alter(&\$data, \$block) {\n" .
				"\t\$GLOBALS['anachron_converted_block'] = [\$block->module, \$block->delta];\n}\n",
		);
		require_once $file;
		$this->extensionInfo('anachron_converted', ['anachron_core_requirement' => '(none)']);
		$data = [];
		$plugin = $this->blockPlugin();

		$this->handler(
			'block_view_alter',
			['anachron_converted_block_view_alter' => 'anachron_converted'],
			'anachron_converted',
		)->alter('block_view', $data, $plugin);

		self::assertSame(['menu_block', 'main-menu'], $GLOBALS['anachron_converted_block']);
	}

	public function testAModuleThatDeclaresCoreEightIsNotTakenForDrupalSeven(): void
	{
		$GLOBALS['anachron_eight_block'] = null;
		mkdir($this->root . '/modules/anachron_eight');
		file_put_contents(
			$this->root . '/modules/anachron_eight/anachron_eight.info.yml',
			"name: Eight\ntype: module\ncore: 8.x\n",
		);
		$file = $this->root . '/modules/anachron_eight/anachron_eight.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_eight_block_view_alter(array &\$build, \$block) {\n" .
				"\t\$GLOBALS['anachron_eight_block'] = \$block instanceof \\Drupal\\Core\\Block\\BlockPluginInterface;\n}\n",
		);
		require_once $file;
		$this->extensionInfo('anachron_eight', [
			'anachron_core_requirement' => '(none)',
			'core' => '8.x',
		]);
		$build = [];
		$plugin = $this->blockPlugin();

		$this->handler(
			'block_view_alter',
			['anachron_eight_block_view_alter' => 'anachron_eight'],
			'anachron_eight',
		)->alter('block_view', $build, $plugin);

		self::assertTrue($GLOBALS['anachron_eight_block']);
	}

	public function testAModuleWrittenForDrupalElevenGetsTheBlockPlugin(): void
	{
		mkdir($this->root . '/modules/anachron_native');
		file_put_contents(
			$this->root . '/modules/anachron_native/anachron_native.info.yml',
			"name: Native\ntype: module\n",
		);
		$file = $this->root . '/modules/anachron_native/anachron_native.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_native_block_view_alter(array &\$build, \$block) {\n" .
				"\t\$GLOBALS['anachron_native_block'] = \$block instanceof \\Drupal\\Core\\Block\\BlockPluginInterface;\n}\n",
		);
		require_once $file;
		$build = [];
		$plugin = $this->blockPlugin();

		$this->handler(
			'block_view_alter',
			['anachron_native_block_view_alter' => 'anachron_native'],
			'anachron_native',
		)->alter('block_view', $build, $plugin);

		self::assertTrue($GLOBALS['anachron_native_block']);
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

	public function testADrupalSevenLoginHookGetsTheEditArrayBeforeTheAccount(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_user_login(&\$edit, \$account) {\n\t\$GLOBALS['anachron_login'] = [\$edit, \$account];\n}\n",
		);
		require_once $file;

		$this->handler('user_login', ['anachron_views_user_login' => 'anachron_views'])->invokeAll(
			'user_login',
			['account'],
		);

		self::assertSame([[], 'account'], $GLOBALS['anachron_login']);
		unset($GLOBALS['anachron_login']);
	}

	public function testADrupalSevenUserUpdateHookGetsAnEditArrayAccountAndCategory(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_user_update(&\$edit, \$account, \$category) {\n" .
				"\t\$GLOBALS['anachron_user_update'] = [\$edit, \$account, \$category];\n}\n",
		);
		require_once $file;

		$this->handler('user_update', [
			'anachron_views_user_update' => 'anachron_views',
		])->invokeAll('user_update', ['account']);

		self::assertSame([[], 'account', 'account'], $GLOBALS['anachron_user_update']);
		unset($GLOBALS['anachron_user_update']);
	}

	public function testADrupalSevenUserPresaveHookSetsAFieldOfTheEntityItChanged(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_user_presave(array &\$edit, \$account, \$category) {\n" .
				"\t\$edit['status'] = 0;\n}\n",
		);
		require_once $file;
		$entity = $this->createMock(FieldableEntityInterface::class);
		$entity->method('hasField')->willReturn(true);
		$entity->expects(self::once())->method('set')->with('status', 0);

		$this->handler('user_presave', [
			'anachron_views_user_presave' => 'anachron_views',
		])->invokeAll('user_presave', [$entity]);
	}

	public function testADrupalSevenAlterReadsItsContextEntityAsDrupalSevenShapedIt(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$this->root . '/modules/anachron_views/anachron_views.info',
			"name = V\n",
		);
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_node_access_records_alter(&\$grants, \$node) {\n" .
				"\t\$grants[] = get_class(\$node);\n}\n",
		);
		require_once $file;
		$grants = [];
		$node = $this->createMock(ContentEntityInterface::class);

		$this->handler('node_access_records_alter', [
			'anachron_views_node_access_records_alter' => 'anachron_views',
		])->alter('node_access_records', $grants, $node);

		self::assertSame([LegacyEntity::class], $grants);
	}

	public function testADrupalSevenNodeLoadHookGetsTheNodesAndTheirTypes(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_node_load(\$nodes, \$types) {\n" .
				"\t\$GLOBALS['anachron_node_load'] = [count(\$nodes), \$types];\n}\n",
		);
		require_once $file;
		$article = $this->createStub(EntityInterface::class);
		$article->method('bundle')->willReturn('article');
		$page = $this->createStub(EntityInterface::class);
		$page->method('bundle')->willReturn('page');

		$this->handler('node_load', [
			'anachron_views_node_load' => 'anachron_views',
		])->invokeAll('node_load', [[$article, $article, $page]]);

		self::assertSame([3, ['article', 'page']], $GLOBALS['anachron_node_load']);
		unset($GLOBALS['anachron_node_load']);
	}

	public function testAByReferenceParameterIsPassedAReferenceNotAWarning(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_by_ref(&\$view, &\$display_id) {\n\t\$display_id = 'changed';\n}\n",
		);
		require_once $file;
		$warnings = [];
		set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
			$warnings[] = $message;
			return true;
		});
		$view = new \stdClass();
		$displayId = 'page';

		try {
			$this->handler('by_ref', ['anachron_views_by_ref' => 'anachron_views'])->invokeAll(
				'by_ref',
				[$view, $displayId],
			);
		} finally {
			restore_error_handler();
		}

		self::assertSame([], $warnings);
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

	public function testAnIncludeFileHookCoreDidNotListIsIncludedAndListed(): void
	{
		$function = 'anachron_incl_only_probe';
		$this->includeModule('anachron_incl_only', 'anachron_incl_only.views.inc');
		$handler = $this->handlerFor('probe', [], ['anachron_incl_only']);
		$handler->setIncludeHooks([
			'probe' => [
				$function => [
					'module' => 'anachron_incl_only',
					'file' => 'modules/anachron_incl_only/anachron_incl_only.views.inc',
				],
			],
		]);

		$list = $this->implementations($handler, 'probe');

		self::assertSame(['anachron_incl_only'], $list->modules);
		self::assertSame([$function], $list->listeners);
	}

	public function testAnIncludeFileHookCoreAlreadyListedIsListedOnce(): void
	{
		$function = 'anachron_incl_once_probe';
		$this->includeModule('anachron_incl_once', 'anachron_incl_once.views.inc');
		$handler = $this->handlerFor(
			'probe',
			[$function => 'anachron_incl_once'],
			['anachron_incl_once'],
		);
		$handler->setIncludeHooks([
			'probe' => [
				$function => [
					'module' => 'anachron_incl_once',
					'file' => 'modules/anachron_incl_once/anachron_incl_once.views.inc',
				],
			],
		]);

		$list = $this->implementations($handler, 'probe');

		self::assertSame([$function], $list->listeners);
	}

	public function testIncludeFileHooksTakeTheirPlaceInModuleOrder(): void
	{
		$modules = ['anachron_incl_a', 'anachron_incl_b', 'anachron_incl_c'];
		$found = [];
		foreach ($modules as $module) {
			$this->includeModule($module, "$module.inc");
			$found["{$module}_probe"] = [
				'module' => $module,
				'file' => "modules/$module/$module.inc",
			];
		}
		$handler = $this->handlerFor(
			'probe',
			['anachron_incl_c_probe' => 'anachron_incl_c'],
			$modules,
		);
		$handler->setIncludeHooks(['probe' => $found]);

		$list = $this->implementations($handler, 'probe');

		self::assertSame(['anachron_incl_a', 'anachron_incl_b', 'anachron_incl_c'], $list->modules);
	}

	public function testAnIncludeFileHookOfAModuleThatIsNotEnabledIsLeftOut(): void
	{
		$handler = $this->handlerFor('probe', [], ['anachron_views']);
		$handler->setIncludeHooks([
			'probe' => [
				'anachron_incl_off_probe' => [
					'module' => 'anachron_incl_off',
					'file' => 'modules/anachron_incl_off/anachron_incl_off.inc',
				],
			],
		]);

		$list = $this->implementations($handler, 'probe');

		self::assertSame([], $list->listeners);
	}

	#[RunInSeparateProcess]
	public function testTheRequirementConstantsAreDefinedBeforeHookRequirementsIsListed(): void
	{
		self::assertFalse(defined('REQUIREMENT_ERROR'));

		$this->list('requirements');

		self::assertSame(
			[-1, 0, 1, 2],
			[REQUIREMENT_INFO, REQUIREMENT_OK, REQUIREMENT_WARNING, REQUIREMENT_ERROR],
		);
	}

	public function testAnImplementsAlterCanRemoveAModuleFromAHooksList(): void
	{
		$this->probeModule('anachron_ia1_a');
		$this->probeModule('anachron_ia1_b', 'unset($implementations["anachron_ia1_c"]);');
		$this->probeModule('anachron_ia1_c');

		$list = $this->probeList(['anachron_ia1_a', 'anachron_ia1_b', 'anachron_ia1_c']);

		self::assertSame(['anachron_ia1_a', 'anachron_ia1_b'], $list->modules);
	}

	public function testAnImplementsAlterCanMoveAModuleToTheEnd(): void
	{
		$this->probeModule(
			'anachron_ia2_a',
			'$g = $implementations["anachron_ia2_a"]; unset($implementations["anachron_ia2_a"]); $implementations["anachron_ia2_a"] = $g;',
		);
		$this->probeModule('anachron_ia2_b');
		$this->probeModule('anachron_ia2_c');

		$list = $this->probeList(['anachron_ia2_a', 'anachron_ia2_b', 'anachron_ia2_c']);

		self::assertSame(['anachron_ia2_b', 'anachron_ia2_c', 'anachron_ia2_a'], $list->modules);
	}

	public function testAnImplementsAlterIsGivenTheHookNameAndAFalseGroupPerModule(): void
	{
		$this->probeModule(
			'anachron_ia3_a',
			'$GLOBALS["anachron_ia3_seen"] = [$hook, $implementations];',
		);

		$this->probeList(['anachron_ia3_a']);

		self::assertSame(['probe', ['anachron_ia3_a' => false]], $GLOBALS['anachron_ia3_seen']);
		unset($GLOBALS['anachron_ia3_seen']);
	}

	public function testAnImplementsAlterOfAModuleThatIsNotEnabledDoesNotRun(): void
	{
		$this->probeModule('anachron_ia4_a');
		$this->probeModule('anachron_ia4_b');
		$this->probeModule('anachron_ia4_off', '$implementations = [];');

		$list = $this->probeList(['anachron_ia4_a', 'anachron_ia4_b']);

		self::assertSame(['anachron_ia4_a', 'anachron_ia4_b'], $list->modules);
	}

	/**
	 * Creates a module whose file defines MODULE_probe() and a hook_module_implements_alter().
	 *
	 * @param string $alter
	 *   The body of the alter function, or an empty string for a module with none.
	 */
	private function probeModule(string $module, string $alter = ''): void
	{
		mkdir($this->root . "/modules/$module", 0777, true);
		file_put_contents($this->root . "/modules/$module/$module.info.yml", "name: $module\n");
		$code = "<?php\nfunction {$module}_probe() {}\n";
		if ($alter !== '') {
			$code .= "function {$module}_module_implements_alter(&\$implementations, \$hook) { $alter }\n";
		}
		file_put_contents($this->root . "/modules/$module/$module.module", $code);
	}

	/**
	 * Lists the probe hook for the given enabled modules, each implementing it.
	 *
	 * @param string[] $modules
	 *   The enabled modules, in module order.
	 */
	private function probeList(array $modules): ImplementationList
	{
		$core = [];
		foreach ($modules as $module) {
			$core["{$module}_probe"] = $module;
		}
		foreach (glob($this->root . '/modules/*/*.module') ?: [] as $file) {
			require_once $file;
		}
		return $this->implementations($this->handlerFor('probe', $core, $modules), 'probe');
	}

	/**
	 * Creates a module directory holding one include file that defines MODULE_probe().
	 */
	private function includeModule(string $module, string $file): void
	{
		mkdir($this->root . "/modules/$module", 0777, true);
		file_put_contents($this->root . "/modules/$module/$module.info.yml", "name: $module\n");
		file_put_contents(
			$this->root . "/modules/$module/$file",
			"<?php\nfunction {$module}_probe() {}\n",
		);
	}

	private function implementations(
		LegacyAlterModuleHandler $handler,
		string $hook,
	): ImplementationList {
		$method = new \ReflectionMethod($handler, 'getHookImplementationList');
		return $method->invoke($handler, $hook);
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

	/**
	 * @param array<string, mixed> $info
	 *   What the info parser reports for the module; no extension list is registered, so a
	 *   handler that builds one fails here.
	 */
	private function extensionInfo(string $module, array $info): void
	{
		$parser = $this->createStub(InfoParserInterface::class);
		$parser->method('parse')->willReturn($info);
		$container = new ContainerBuilder();
		$container->set('info_parser', $parser);
		\Drupal::setContainer($container);
	}

	private function blockPlugin(): BlockPluginInterface
	{
		$plugin = $this->createStub(BlockBase::class);
		$plugin->method('getPluginDefinition')->willReturn(['provider' => 'menu_block']);
		$plugin->method('getDerivativeId')->willReturn('main-menu');
		$plugin->method('getPluginId')->willReturn('retrofit_block:main-menu');
		$plugin->method('label')->willReturn('Main menu');
		return $plugin;
	}

	private function handler(
		string $hook,
		array $implementations,
		string $module = 'anachron_views',
	): LegacyAlterModuleHandler {
		return $this->handlerFor($hook, $implementations, [$module]);
	}

	public function testAFailedQueryAlterOnAnAccessTaggedSelectMatchesNothing(): void
	{
		$select = $this->selectExpectingWhere(1);
		$select->addTag('node_access');

		$this->failClosed('query_alter', $select);
	}

	public function testAFailedQueryAlterSeesTheTagsBehindAPagerExtender(): void
	{
		$select = $this->selectExpectingWhere(1);
		$select->addTag('node_access');

		$this->failClosed(
			'query_alter',
			new PagerSelectExtender($select, $this->createStub(Connection::class)),
		);
	}

	public function testAFailedQueryAlterLeavesAnUntaggedSelectAlone(): void
	{
		$select = $this->selectExpectingWhere(0);
		$select->addTag('node_list');

		$this->failClosed('query_alter', $select);
	}

	public function testAFileWithOnlyAClassIsNotIncludedForAMethodNamedLikeAHook(): void
	{
		$classOnly = $this->root . '/modules/anachron_views/behavior.inc';
		$withHook = $this->root . '/modules/anachron_views/hooks.inc';
		file_put_contents(
			$classOnly,
			"<?php\nclass B extends Missing { function options_init() {} }\n",
		);
		file_put_contents($withHook, "<?php\nfunction anachron_views_init() {}\n");
		$handler = $this->handler('init', []);
		$includes = new \ReflectionProperty($handler, 'hookIncludes');
		$includes->setValue($handler, ['init' => [$classOnly, $withHook]]);

		(new \ReflectionMethod($handler, 'dropMethodsNamedLikeHooks'))->invoke($handler, 'init');

		self::assertSame(['init' => [$withHook]], $includes->getValue($handler));
	}

	public function testAnElementTypeADrupalSevenModuleDeclaresGetsItsDefaults(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			"<?php\nfunction anachron_views_element_info() { return ['anachron_box' => ['#input' => true]]; }\n",
		);
		require_once $file;
		$handler = $this->handler('element_info', [
			'anachron_views_element_info' => 'anachron_views',
		]);
		$types = [];

		$handler->alter('element_info', $types);

		self::assertTrue($types['anachron_box']['#input']);
	}

	public function testADrupalSevenMenuHookGetsTheMenuAsAnArray(): void
	{
		$file = $this->root . '/modules/anachron_views/anachron_views.module';
		file_put_contents(
			$file,
			'<?php function anachron_views_menu_insert($menu) { $GLOBALS["anachron_menu"] = $menu["menu_name"]; }',
		);
		require_once $file;
		$menu = $this->createStub(\Drupal\system\Entity\Menu::class);
		$menu->method('id')->willReturn('tools');
		$handler = $this->handler('menu_insert', [
			'anachron_views_menu_insert' => 'anachron_views',
		]);

		$handler->invokeAll('menu_insert', [$menu]);

		self::assertSame('tools', $GLOBALS['anachron_menu']);
		unset($GLOBALS['anachron_menu']);
	}

	private function selectExpectingWhere(int $times): Select
	{
		$select = $this->getMockBuilder(Select::class)
			->disableOriginalConstructor()
			->onlyMethods(['where'])
			->getMock();
		$select->expects($this->exactly($times))->method('where')->with('1 = 0');
		return $select;
	}

	private function failClosed(string $hook, object $query): mixed
	{
		return (new \ReflectionMethod(LegacyAlterModuleHandler::class, 'failClosed'))->invoke(
			null,
			$hook,
			[$query],
		);
	}

	/**
	 * @param array<string, string> $implementations
	 *   Core's list for the hook, as module names by function name.
	 * @param string[] $modules
	 *   The enabled modules, in module order.
	 */
	private function handlerFor(
		string $hook,
		array $implementations,
		array $modules,
	): LegacyAlterModuleHandler {
		$cache = $this->createStub(CacheBackendInterface::class);
		$cache
			->method('get')
			->willReturn((object) ['data' => ['hook_list' => [$hook => $implementations]]]);
		$list = [];
		foreach ($modules as $module) {
			$list[$module] = [
				'type' => 'module',
				'pathname' => "modules/$module/$module.info.yml",
				'filename' => "$module.info.yml",
			];
		}
		return new LegacyAlterModuleHandler(
			$this->root,
			$list,
			$this->createStub(KeyValueFactoryInterface::class),
			new CallableResolver(new ClassResolver($this->createStub(ContainerInterface::class))),
			$cache,
		);
	}
}

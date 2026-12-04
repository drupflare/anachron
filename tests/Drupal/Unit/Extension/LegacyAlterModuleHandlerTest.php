<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Tests\Drupal\Unit\Extension;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\DependencyInjection\ClassResolver;
use Drupal\Core\Hook\ImplementationList;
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
		$cache = $this->createStub(CacheBackendInterface::class);
		$cache
			->method('get')
			->willReturn((object) ['data' => ['hook_list' => [$hook => $implementations]]]);
		$handler = new LegacyAlterModuleHandler(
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
		$method = new \ReflectionMethod($handler, 'getHookImplementationList');
		return $method->invoke($handler, $hook);
	}
}

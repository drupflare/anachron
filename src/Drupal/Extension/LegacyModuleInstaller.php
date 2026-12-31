<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Config\UnmetDependenciesException;
use Drupal\Core\Extension\ModuleInstaller;
use Drupal\field\Entity\FieldStorageConfig;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheSchema;
use Drupflare\Anachron\Drupal\Database\LegacyPrimaryKey;
use Drupflare\Anachron\Drupal\Menu\LegacyMenu;
use ReflectionFunction;
use Throwable;

/**
 * Runs the install-time hooks of a legacy module the way Drupal 7 did.
 *
 * The installer calls a module's schema function itself instead of asking the module handler.
 * That call gives a Drupal 7 cache table the Drupal 11 cache columns, and reaches the Drupal 7
 * name of a hook that a renamed core-collision module kept. A module whose configuration needs the
 * node body field storage, which the Drupal 8 standard profile supplied, gets that storage.
 */
class LegacyModuleInstaller extends ModuleInstaller
{
	public function install(array $module_list, $enable_dependencies = true)
	{
		$this->createLaterProfileSchemas($module_list);
		$this->createMenuTables($module_list);
		try {
			return parent::install($module_list, $enable_dependencies);
		} catch (Throwable $e) {
			if (
				!($e instanceof UnmetDependenciesException) ||
				!str_contains($e->getMessage(), 'field.storage.node.body') ||
				!$this->addBodyStorage()
			) {
				throw $e;
			}
			return parent::install($module_list, $enable_dependencies);
		}
	}

	/**
	 * Creates the Drupal 7 menu tables, which a Drupal 7 hook_menu() may query.
	 *
	 * @param string[] $module_list
	 *   The modules of this install call.
	 */
	private function createMenuTables(array $module_list): void
	{
		$paths = \Drupal::service('extension.list.module');
		foreach ($module_list as $module) {
			if (
				$paths->exists($module) &&
				is_file("$this->root/{$paths->getPath($module)}/$module.info")
			) {
				LegacyMenu::ensureTables();
				return;
			}
		}
	}

	/**
	 * Creates the node body field storage the Drupal 8 standard profile shipped.
	 *
	 * Drupal 11 creates it only when a content type asks for a body.
	 *
	 * @return bool
	 *   True when the storage exists afterwards.
	 */
	private function addBodyStorage(): bool
	{
		if (FieldStorageConfig::loadByName('node', 'body') !== null) {
			return false;
		}
		if (
			!$this->moduleHandler->moduleExists('node') ||
			!$this->moduleHandler->moduleExists('text')
		) {
			return false;
		}
		FieldStorageConfig::create([
			'field_name' => 'body',
			'entity_type' => 'node',
			'type' => 'text_with_summary',
		])->save();
		return true;
	}

	/**
	 * Creates the tables of the profile's modules that a later install batch enables.
	 *
	 * Drupal 11 installs a profile in batches of modules, and a module's install hook can write to a
	 * table that a module of a later batch defines. Drupal 7 ran a module's schema before its install
	 * hook, so the table existed when a hook wrote to it.
	 *
	 * @param string[] $module_list
	 *   The modules of this install call, which the installer sets up itself.
	 */
	private function createLaterProfileSchemas(array $module_list): void
	{
		$profile = \Drupal::installProfile();
		if (
			!is_string($profile) ||
			$profile === '' ||
			!defined('MAINTENANCE_MODE') ||
			MAINTENANCE_MODE !== 'install'
		) {
			return;
		}
		$paths = \Drupal::service('extension.list.module');
		foreach (install_profile_info($profile)['install'] as $module) {
			// a later module's schema can need its classes, which are not registered yet; only
			// drupal 7 code expects a table before its owner installs
			if (
				in_array($module, $module_list, true) ||
				$this->moduleHandler->moduleExists($module) ||
				!DrupalSevenExtension::owns(
					"$this->root/{$paths->getPath($module)}/$module.install",
				)
			) {
				continue;
			}
			$this->moduleHandler->load($module);
			$this->moduleHandler->loadInclude($module, 'install');
			$this->installSchema($module);
		}
	}

	/**
	 * Creates the tables of a module's hook_schema() that do not exist yet.
	 *
	 * @param string $module
	 *   The module's machine name.
	 */
	protected function installSchema(string $module): void
	{
		$schema = $this->connection->schema();
		foreach ($this->invoke($module, 'schema') ?? [] as $name => $table) {
			if (!$schema->tableExists($name)) {
				$schema->createTable($name, $table);
			}
		}
	}

	protected function invoke(string $module, string $hook, array $args = []): mixed
	{
		if ($this->isForeignImplementation($module, $hook)) {
			return null;
		}
		if ($hook === 'install' && $this->addsBodyFields($module)) {
			anachron_require_text_with_summary();
			$this->addBodyStorage();
		}
		try {
			$result =
				$this->keptInvoke($module, $hook, $args) ?? parent::invoke($module, $hook, $args);
		} catch (Throwable $error) {
			$path = \Drupal::service('extension.list.module')->getPath($module);
			if (!is_file("$this->root/$path/$module.info")) {
				throw $error;
			}
			// drupal 7 install code may fail on the newer runtime; the install goes on and logs it
			DrupalSevenFailure::record("$module $hook", $error);
			return null;
		}
		if ($hook !== 'schema' || !is_array($result)) {
			return $result;
		}
		return LegacyCacheSchema::withBackendColumns(LegacyPrimaryKey::forSqlite($result));
	}

	// drupal 7's node_add_body_field() made the storage; drupal 11's expects it to exist
	private function addsBodyFields(string $module): bool
	{
		$path = \Drupal::service('extension.list.module')->getPath($module);
		$file = "$this->root/$path/$module.install";
		return is_file($file) &&
			str_contains((string) file_get_contents($file), 'node_add_body_field(');
	}

	/**
	 * Tells whether a core module's hook function of the Drupal 7 name belongs to the renamed copy.
	 *
	 * The renamed copy keeps its non-colliding functions under the Drupal 7 module name, which
	 * is also the name of the core module, so the installer would run them for core.
	 *
	 * @param string $module
	 *   The module's machine name.
	 * @param string $hook
	 *   The hook name.
	 *
	 * @return bool
	 *   True when the function is declared outside the module's own directory.
	 */
	private function isForeignImplementation(string $module, string $hook): bool
	{
		if (!ModuleAliases::enabled() || !isset(ModuleAliases::TABLE[$module])) {
			return false;
		}
		$function = "{$module}_$hook";
		if (!function_exists($function)) {
			return false;
		}
		$file = (new ReflectionFunction($function))->getFileName();
		$directory = realpath(
			$this->root . '/' . \Drupal::service('extension.list.module')->getPath($module),
		);
		return $file === false || $directory === false || !str_starts_with($file, $directory . '/');
	}

	/**
	 * Calls the Drupal 7 named implementation of a hook for a renamed module.
	 *
	 * @param string $module
	 *   The module's machine name on Drupal 11.
	 * @param string $hook
	 *   The hook name.
	 * @param array<int, mixed> $args
	 *   The hook arguments.
	 *
	 * @return mixed
	 *   The implementation's result, or null when the module is not renamed or kept none.
	 */
	private function keptInvoke(string $module, string $hook, array $args): mixed
	{
		$legacy = array_search($module, ModuleAliases::TABLE, true);
		if ($legacy === false || function_exists("{$module}_$hook")) {
			return null;
		}
		$function = ModuleAliases::keptImplementation(
			$legacy,
			$hook,
			$this->root . '/' . \Drupal::service('extension.list.module')->getPath($module),
		);
		return $function === null ? null : $function(...$args);
	}
}

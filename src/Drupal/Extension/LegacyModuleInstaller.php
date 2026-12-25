<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Config\UnmetDependenciesException;
use Drupal\Core\Extension\ModuleInstaller;
use Drupal\field\Entity\FieldStorageConfig;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheSchema;
use Drupflare\Anachron\Drupal\Database\LegacyPrimaryKey;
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
	protected function invoke(string $module, string $hook, array $args = []): mixed
	{
		if ($this->isForeignImplementation($module, $hook)) {
			return null;
		}
		$result = $this->keptInvoke($module, $hook, $args) ?? parent::invoke($module, $hook, $args);
		if ($hook !== 'schema' || !is_array($result)) {
			return $result;
		}
		return LegacyCacheSchema::withBackendColumns(LegacyPrimaryKey::forSqlite($result));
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
			$this->root . '/' . $this->moduleHandler->getModule($module)->getPath(),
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
			$this->root . '/' . $this->moduleHandler->getModule($module)->getPath(),
		);
		return $function === null ? null : $function(...$args);
	}
}

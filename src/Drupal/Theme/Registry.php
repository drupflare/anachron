<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Theme;

use Drupal\Core\Theme\ActiveTheme;
use Drupal\Core\Theme\Registry as CoreRegistry;
use Drupal\Core\Utility\ThemeRegistry;
use Drupal\views\ViewExecutable;
use Drupal\views_ui\Hook\ViewsUiThemeHooks;
use Drupflare\Anachron\Drupal\Extension\ModuleAliases;

/**
 * @phpstan-type RegistryData array<string, array{
 *     type: string,
 *     template: string,
 *     path: string,
 *    'preprocess functions': callable[],
 * }>
 */
final class Registry extends CoreRegistry
{
	/**
	 * Processes one extension into a registry array, for `_theme_process_registry()`.
	 *
	 * @param array<string, mixed> $cache
	 * @param-out array $cache
	 */
	public function processLegacy(
		array &$cache,
		string $name,
		string $type,
		string $theme,
		string $path,
	): void {
		$this->processExtension($cache, $name, $type, $theme, $path);
	}

	/**
	 * @param RegistryData $cache
	 * @param-out array $cache
	 */
	protected function processExtension(array &$cache, $name, $type, $theme, $path): void
	{
		$legacy = self::aliasedName($name, $type);
		if ($legacy === null) {
			$this->processLegacyExtension($cache, $name, $type, $theme, $path);
			return;
		}
		// built apart and renamed, so core's theme hooks of the same names stay core's
		$own = [];
		$this->processLegacyExtension($own, $name, $type, $theme, $path);
		foreach ($own as $hook => $info) {
			$clash = str_starts_with($hook, $legacy . '_') || $hook === $legacy;
			// a module's own preprocess was renamed at ingest, so this name is core's
			if ($clash && isset($info['preprocess functions'])) {
				$info['preprocess functions'] = array_values(
					array_diff($info['preprocess functions'], ['template_preprocess_' . $hook]),
				);
			}
			$cache[$clash ? 'anachron_' . $hook : $hook] = $info;
		}
	}

	/**
	 * Tells a compatibility theme function that would replace a template core still ships.
	 *
	 * Core preprocesses the variables for its own template, so the Drupal 7 function would get
	 * them in the wrong shape; core's template also reads what a Drupal 7 caller passes.
	 *
	 * @param array<string, mixed> $info
	 *   The registry entry.
	 */
	private static function shadowsCoreTemplate(array $info, string $function): bool
	{
		$themePath = $info['theme path'] ?? '';
		return is_string($themePath) &&
			str_starts_with($themePath, 'core/') &&
			str_starts_with(
				(string) (new \ReflectionFunction($function))->getFileName(),
				dirname(__DIR__) . '/functions/',
			);
	}

	private static function aliasedName(string $name, string $type): ?string
	{
		return $type === 'module' && ModuleAliases::enabled() && str_starts_with($name, 'anachron_')
			? substr($name, strlen('anachron_'))
			: null;
	}

	/**
	 * @param RegistryData $cache
	 * @param-out array $cache
	 */
	private function processLegacyExtension(
		array &$cache,
		string $name,
		string $type,
		string $theme,
		string $path,
	): void {
		parent::processExtension($cache, $name, $type, $theme, $path);
		$modulePath = $path;
		$this->useRenamedTemplatePreprocess($cache, $name, $modulePath);

		foreach ($cache as $theme_hook => $info) {
			if (method_exists(HookPreprocess::class, $theme_hook)) {
				$cache[$theme_hook]['preprocess functions'][] =
					HookPreprocess::class . '::' . $theme_hook;
			}
			if ($type === 'module') {
				$theme_function = $info['function'] ?? 'theme_' . $theme_hook;
				if (
					is_string($theme_function) &&
					function_exists($theme_function) &&
					!self::shadowsCoreTemplate($info, $theme_function)
				) {
					$cache[$theme_hook]['template'] = 'theme-function';
					$cache[$theme_hook]['path'] = '@retrofit';
					$cache[$theme_hook]['retrofit function'] = $theme_function;
				} else {
					// In Drupal 7, the `path` did not append the `templates` directory
					// if the `path` was not set. In Drupal 8 this changed to follow community
					// practices of putting all templates under the `template` directory.
					$template = $info['template'] ?? $theme_hook;
					$path = isset($info['path'])
						? $info['path'] . '/' . $template . '.tpl.php'
						: '';
					$themePath = isset($info['theme path'])
						? $info['theme path'] . '/' . $template . '.tpl.php'
						: '';
					if ($path !== '' && file_exists($path)) {
						$cache[$theme_hook]['phptemplate'] = $path;
						$cache[$theme_hook]['template'] = 'theme-phptemplate';
						$cache[$theme_hook]['path'] = '@retrofit';
					} elseif ($themePath !== '' && file_exists($themePath)) {
						$cache[$theme_hook]['phptemplate'] = $themePath;
						$cache[$theme_hook]['template'] = 'theme-phptemplate';
						$cache[$theme_hook]['path'] = '@retrofit';
					} elseif (
						($info['theme path'] ?? null) === $modulePath &&
						$this->isLegacyModule($name, $modulePath) &&
						!$this->hasTwig($info)
					) {
						// the theme function may sit in an include a menu item loads later, so
						// it is looked up when the hook renders
						$cache[$theme_hook]['template'] = 'theme-function';
						$cache[$theme_hook]['path'] = '@retrofit';
						$cache[$theme_hook]['retrofit function'] = $theme_function;
					}
				}
			}
		}

		if ($type === 'theme_engine') {
			$templates = drupal_find_theme_templates($cache, '.tpl.php', $path);
			foreach ($templates as $theme_hook => $info) {
				$cache[$theme_hook]['phptemplate'] =
					$info['path'] . '/' . $info['template'] . '.tpl.php';
				$cache[$theme_hook]['template'] = 'theme-phptemplate';
				$cache[$theme_hook]['path'] = '@retrofit';
			}
		}

		$cache['form_required_marker'] = [
			'render element' => 'element',
			'type' => 'module',
			'template' => 'theme-function',
			'path' => '@retrofit',
		];
	}

	/**
	 * Runs a renamed Drupal 7 preprocess function in place of core's function of the same name.
	 *
	 * Only the hooks this module declares change. A collision rename gives a delivered module's
	 * `template_preprocess_HOOK` the `anachron_` prefix, so the lookup must find that name.
	 *
	 * @param RegistryData $cache
	 * @param-out array $cache
	 */
	private function useRenamedTemplatePreprocess(
		array &$cache,
		string $name,
		string $modulePath,
	): void {
		if (!ModuleAliases::enabled() || !str_starts_with($name, 'anachron_')) {
			return;
		}
		foreach ($cache as $hook => $info) {
			$renamed = 'anachron_template_preprocess_' . $hook;
			if (
				($info['type'] ?? null) !== 'module' ||
				($info['theme path'] ?? null) !== $modulePath ||
				!function_exists($renamed)
			) {
				continue;
			}
			$functions = array_filter(
				$info['preprocess functions'] ?? [],
				fn($function) => $function !== 'template_preprocess_' . $hook,
			);
			$cache[$hook]['preprocess functions'] = [$renamed, ...array_values($functions)];
		}
	}

	/**
	 * @param array<string, mixed> $info
	 */
	private function hasTwig(array $info): bool
	{
		$dir = $info['path'] ?? '';
		$template = $info['template'] ?? '';
		return is_string($dir) &&
			is_string($template) &&
			is_file("{$this->root}/$dir/$template.html.twig");
	}

	private function isLegacyModule(string $name, string $path): bool
	{
		if (is_file("{$this->root}/$path/$name.info")) {
			return true;
		}
		$info = \Drupal::hasContainer()
			? \Drupal::service('extension.list.module')->getAllAvailableInfo()[$name] ?? []
			: [];
		return ($info['anachron_core_requirement'] ?? null) === '(none)' && !isset($info['core']);
	}

	/**
	 * Core's preview section preprocess reads the view as a ViewExecutable, and ThemeManager calls it
	 * before the module handler, so a Drupal 7 view needs the check here.
	 *
	 * @param RegistryData $cache
	 * @param-out array $cache
	 */
	private function wrapCorePreviewSection(array &$cache): void
	{
		$core = ViewsUiThemeHooks::class . ':preprocessViewPreviewSection';
		if (($cache['views_ui_view_preview_section']['initial preprocess'] ?? null) === $core) {
			$cache['views_ui_view_preview_section']['initial preprocess'] =
				self::class . '::preprocessViewPreviewSection';
		}
	}

	/**
	 * @param array<string, mixed> $variables
	 * @param array<string, mixed> $info
	 */
	public static function preprocessViewPreviewSection(
		array &$variables,
		string $hook,
		array $info,
	): void {
		if (!(($variables['view'] ?? null) instanceof ViewExecutable)) {
			return;
		}
		$core = \Drupal::service('callable_resolver')->getCallableFromDefinition(
			ViewsUiThemeHooks::class . ':preprocessViewPreviewSection',
		);
		$core($variables);
	}

	/**
	 * @param array<string, array{'preprocess functions': callable[]}> $cache
	 * @param-out array $cache
	 */
	protected function postProcessExtension(array &$cache, ActiveTheme $theme): void
	{
		parent::postProcessExtension($cache, $theme);
		if (ModuleAliases::enabled()) {
			$this->wrapCorePreviewSection($cache);
		}
		// Add all `hook_process_HOOK` as preprocess functions.
		$prefixes = array_keys($this->moduleHandler->getModuleList());
		foreach (array_reverse($theme->getBaseThemeExtensions()) as $base) {
			$prefixes[] = $base->getName();
		}
		if ($theme->getEngine()) {
			$prefixes[] = $theme->getEngine() . '_engine';
		}
		$prefixes[] = $theme->getName();

		foreach ($cache as $hook => $info) {
			foreach ($prefixes as $prefix) {
				if (function_exists($prefix . '_process')) {
					$cache[$hook]['preprocess functions'][] = $prefix . '_process';
				}
				if (function_exists($prefix . '_process_' . $hook)) {
					$cache[$hook]['preprocess functions'][] = $prefix . '_process_' . $hook;
				}
			}
		}
	}
}

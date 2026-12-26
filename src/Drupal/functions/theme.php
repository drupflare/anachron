<?php

declare(strict_types=1);

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\UserSession;
use Drupal\views\ViewExecutable;
use Drupflare\Anachron\Drupal\Extension\ExtensionWrapper;
use Drupflare\Anachron\Drupal\Extension\ModuleAliases;
use Drupflare\Anachron\Drupal\Theme\Registry;

/**
 * @return array<string, ExtensionWrapper>
 */
function list_themes(bool $refresh = false): array
{
	$list = [];
	$service = \Drupal::service('theme_handler');
	if ($service instanceof ThemeHandlerInterface) {
		$list = array_map(ExtensionWrapper::class . '::create', $service->listInfo());
	}
	return $list;
}

/**
 * A Drupal 7 caller may pass several suggestions; the first one the registry has is used.
 *
 * @param string|string[] $hook
 * @param array<string, mixed> $variables
 */
function theme(string|array $hook, array $variables = []): string
{
	$registry = \Drupal::service('theme.registry')->getRuntime();
	// a drupal 7 views call gets the legacy definition; a core view object gets core's
	$legacyView =
		ModuleAliases::enabled() && !(($variables['view'] ?? null) instanceof ViewExecutable);
	$suggestions = (array) $hook;
	$chosen = end($suggestions);
	foreach ($suggestions as $suggestion) {
		$legacy =
			$legacyView &&
			str_starts_with($suggestion, 'views_') &&
			$registry->has('anachron_' . $suggestion);
		if ($legacy || $registry->has($suggestion)) {
			$chosen = $legacy ? 'anachron_' . $suggestion : $suggestion;
			break;
		}
	}
	// a drupal 7 caller passes a row object, which the username theme cannot read
	if ($chosen === 'username' && ($variables['account'] ?? null) instanceof \stdClass) {
		$variables['account'] = new UserSession([
			'uid' => (int) $variables['account']->uid,
			'name' => (string) ($variables['account']->name ?? ''),
		]);
	}
	$build['#theme'] = $chosen;
	if ($chosen === 'table' || str_starts_with((string) $chosen, 'table__')) {
		$variables = anachron_d7_table_cells($variables);
	}
	foreach ($variables as $key => $variable) {
		$build["#$key"] = $variable;
	}
	$renderer = \Drupal::service('renderer');
	assert($renderer instanceof RendererInterface);
	return (string) $renderer->renderInIsolation($build);
}

/**
 * Marks string cells as markup, which Drupal 7's theme_table() printed unescaped.
 *
 * @param array<string, mixed> $variables
 *
 * @return array<string, mixed>
 */
function anachron_d7_table_cells(array $variables): array
{
	$cells = static fn(array $row): array => array_map(static function (mixed $cell): mixed {
		if (is_string($cell)) {
			return Markup::create($cell);
		}
		if (is_array($cell) && is_string($cell['data'] ?? null)) {
			$cell['data'] = Markup::create($cell['data']);
		}
		return $cell;
	}, $row);
	if (is_array($variables['header'] ?? null)) {
		$variables['header'] = $cells($variables['header']);
	}
	foreach ($variables['rows'] ?? [] as $index => $row) {
		if (is_array($row['data'] ?? null)) {
			$variables['rows'][$index]['data'] = $cells($row['data']);
		} elseif (is_array($row)) {
			$variables['rows'][$index] = $cells($row);
		}
	}
	return $variables;
}

/**
 * @param array<string, mixed> $cache
 * @param-out array $cache
 */
function _theme_process_registry(
	array &$cache,
	string $name,
	string $type,
	string $theme,
	string $path,
): void {
	$registry = \Drupal::service('theme.registry');
	if ($registry instanceof Registry) {
		$registry->processLegacy($cache, $name, $type, $theme, $path);
	}
}

function path_to_theme(): string
{
	return \Drupal::theme()->getActiveTheme()->getPath();
}

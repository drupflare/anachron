<?php

declare(strict_types=1);

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Drupal\Core\Render\RendererInterface;
use Drupflare\Anachron\Drupal\Extension\ExtensionWrapper;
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
 * @param array<string, mixed> $variables
 */
function theme(string $hook, array $variables = []): MarkupInterface|string
{
	$build['#theme'] = $hook;
	foreach ($variables as $key => $variable) {
		$build["#$key"] = $variable;
	}
	$renderer = \Drupal::service('renderer');
	assert($renderer instanceof RendererInterface);
	return $renderer->render($build);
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

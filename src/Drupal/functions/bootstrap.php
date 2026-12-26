<?php

declare(strict_types=1);

use Drupal\Component\Render\FormattableMarkup;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Controller\TitleResolverInterface;
use Drupal\Core\Extension\ExtensionPathResolver;
use Drupflare\Anachron\Drupal\Controller\RetrofitTitleResolver;
use Drupflare\Anachron\Drupal\Database\PersistedSchema;
use Drupflare\Anachron\Drupal\Database\VariableTable;
use Drupflare\Anachron\Drupal\Extension\LegacyProfile;
use Drupflare\Anachron\Drupal\Translation\LegacyPlaceholders;
use Drupflare\Anachron\Php\PhaseTrace;

function check_plain(MarkupInterface|\Stringable|string|int|float|bool|null $text): string
{
	return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function conf_path(bool $require_settings = true, bool $reset = false): string
{
	$conf = \Drupal::getContainer()->getParameter('site.path');
	assert(is_string($conf));
	return $conf;
}

/**
 * Returns the name of the installed profile, or `standard` when the site has none, as Drupal 7 did.
 */
function drupal_get_profile(): string
{
	$installed = \Drupal::installProfile();
	return LegacyProfile::current(
		is_string($installed) && $installed !== '' ? $installed : 'standard',
	);
}

function drupal_get_filename(
	string $type,
	string $name,
	?string $filename = null,
	bool $trigger_error = false,
): ?string {
	$pathResolver = \Drupal::service('extension.path.resolver');
	assert($pathResolver instanceof ExtensionPathResolver);
	return $pathResolver->getPathname($type, $name);
}

/**
 * @return false|array{fields: array<string, array{serialize: bool, type: string, default: mixed, 'not null'?: bool}>}
 */
function drupal_get_schema(?string $table = null, ?bool $rebuild = false): array|bool
{
	$schema = &drupal_static(__FUNCTION__);
	$built_for = &drupal_static(__FUNCTION__ . ':modules');
	$count = count(\Drupal::moduleHandler()->getModuleList());
	// a module installed since the schema was built has tables it does not hold
	$stale = isset($schema) && $built_for !== $count;
	if (!isset($schema) || $rebuild || $stale) {
		$built_for = $count;
		if (!$rebuild && !$stale && ($cached = \Drupal::cache()->get(__FUNCTION__))) {
			$schema = $cached->data;
		} else {
			$module_handler = \Drupal::moduleHandler();
			$modules = $module_handler->getModuleList();
			$signature = PersistedSchema::signature($modules, \Drupal::root());
			$schema =
				!$rebuild && $signature !== null
					? PhaseTrace::around(
						'drupal_get_schema load persisted',
						static fn() => PersistedSchema::load($signature),
						true,
					)
					: null;
			if ($schema === null) {
				$why = $rebuild ? 'rebuild' : ($signature === null ? 'unsigned' : 'no match');
				$schema = PhaseTrace::around(
					"drupal_get_schema compute ($why)",
					static function () use ($modules, $module_handler): array {
						$schema = [];
						foreach ($modules as $name => $module) {
							if ($module_handler->loadInclude($name, 'install')) {
								foreach (
									(array) $module_handler->invoke($name, 'schema')
									as $table_name => $table_schema
								) {
									if (is_array($table_schema)) {
										if (empty($table_schema['module'])) {
											$table_schema['module'] = $name;
										}
										if (empty($table_schema['name'])) {
											$table_schema['name'] = $table_name;
										}
										$schema[$table_name] = $table_schema;
									}
								}
							}
						}
						return $schema;
					},
					true,
				);
				if ($signature !== null) {
					PersistedSchema::save($signature, $schema);
				}
			}
			// system's drupal 7 table, which no hook_schema() declares; strongarm alters it
			$schema['variable'] ??= VariableTable::schema() + [
				'module' => 'system',
				'name' => 'variable',
			];
			drupal_alter('schema', $schema);
			\Drupal::cache()->set(__FUNCTION__, $schema);
		}
	}
	if (!isset($table)) {
		return $schema;
	}
	if (isset($schema[$table])) {
		return $schema[$table];
	} else {
		return false;
	}
}

function drupal_hash_base64(string $data): string
{
	return Crypt::hashBase64($data);
}

function drupal_is_https(): bool
{
	return \Drupal::request()->isSecure();
}

function get_t(): string
{
	return 't';
}

function drupal_set_title(
	?string $title = null,
	int $output = CHECK_PLAIN,
): array|string|\Stringable|null {
	$titleResolver = \Drupal::service('title_resolver');
	assert($titleResolver instanceof TitleResolverInterface);
	if ($title !== null && $titleResolver instanceof RetrofitTitleResolver) {
		$storedTitle = $output === PASS_THROUGH ? $title : check_plain($title);
		$titleResolver->setStoredTitle($storedTitle);
	}

	$route = \Drupal::routeMatch()->getRouteObject();
	if ($route === null) {
		return null;
	}

	return $titleResolver->getTitle(\Drupal::request(), $route);
}

function drupal_get_title(): array|string|\Stringable|null
{
	$titleResolver = \Drupal::service('title_resolver');
	assert($titleResolver instanceof TitleResolverInterface);

	$route = \Drupal::routeMatch()->getRouteObject();
	if ($route === null) {
		return null;
	}

	return $titleResolver->getTitle(\Drupal::request(), $route);
}

/**
 * @param array<string, string> $args
 */
function format_string(string $string, array $args = []): MarkupInterface
{
	[$string, $args] = LegacyPlaceholders::convert($string, $args);
	return new FormattableMarkup($string, $args);
}

function request_uri(): string
{
	return \Drupal::request()->getRequestUri();
}

/**
 * @param mixed[] $variables
 */
function watchdog(
	string $type,
	string|\Stringable $message,
	array $variables = [],
	int $severity = WATCHDOG_NOTICE,
	?string $link = null,
): void {
	if (LegacyPlaceholders::has($variables)) {
		[$message, $variables] = LegacyPlaceholders::inline((string) $message, $variables);
	}
	$variables['link'] = $link ?? '';
	\Drupal::logger($type)->log($severity, $message, $variables);
}

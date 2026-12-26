<?php

declare(strict_types=1);

use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\NestedArray;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Asset\LibraryDiscoveryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Extension\ExtensionPathResolver;
use Drupal\Core\Form\EnforcedResponseException;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Template\AttributeValueBase;
use Drupal\Core\DrupalKernel;
use Drupflare\Anachron\Drupal\Cache\LegacyCacheCollector;
use Drupflare\Anachron\Drupal\DB;
use Drupflare\Anachron\Drupal\Entity\LegacyEntityInfo;
use Drupflare\Anachron\Drupal\Entity\LegacyEntityTypes;
use Drupflare\Anachron\Drupal\Extension\IncludeTimePath;
use Drupflare\Anachron\Drupal\Extension\InfoFileFallback;
use Drupflare\Anachron\Drupal\Extension\ModuleAliases;
use Drupflare\Anachron\Drupal\Render\AttachmentResponseSubscriber;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Symfony\Component\HttpFoundation\RedirectResponse;

function drupal_encode_path(?string $path): string
{
	// drupal 7 read null as an empty string
	$path = (string) $path;
	return UrlHelper::encodePath($path);
}

/**
 * @todo flush out
 * this cannot call Url objects because they may generate routes and could
 * cause a recurvise router rebuild. Copy the original code from D7.
 *
 * @link https://git.drupalcode.org/project/drupal/-/blob/7.x/includes/common.inc#L2300
 */
function url(?string $path = null, array $options = []): string
{
	if ($path === null) {
		return '/';
	}

	if ($path[0] !== '/') {
		$path = "/$path";
	}
	return $path;
}

/**
 * @param array{attributes?: array<string, string[]>, html?: bool} $options
 */
function l(\Stringable|string $text, string $path, array $options = []): string
{
	$text = (string) $text;
	// Merge in defaults.
	$options += [
		'attributes' => [],
		'html' => false,
	];
	return '<a href="' .
		check_plain(url($path, $options)) .
		'"' .
		drupal_attributes($options['attributes']) .
		'>' .
		($options['html'] ? $text : check_plain($text)) .
		'</a>';
}

/**
 * @param array<string, string|string[]>|Attribute $attributes
 */
function drupal_attributes(array|Attribute $attributes = []): string
{
	if ($attributes instanceof Attribute) {
		$attributes = $attributes->toArray();
	}
	foreach ($attributes as $attribute => &$data) {
		$data = $data instanceof AttributeValueBase ? $data->value() : $data;
		if ($data === false) {
			unset($attributes[$attribute]);
			continue;
		}
		$data =
			$data === true
				? (string) $attribute
				: $attribute .
					'="' .
					check_plain(implode(' ', is_array($data) ? $data : [$data])) .
					'"';
	}
	// @note: PHPStan doesn't recognize the shape of $attributes is re-written
	// by reference.
	return $attributes ? ' ' . implode(' ', $attributes) : '';
}

/**
 * @param array<int, int|string>|false $ids
 * @param array<string, mixed> $conditions
 *
 * @return array<int|string, EntityInterface|LegacyEntity>|EntityInterface|LegacyEntity|null
 *   A Drupal 7 caller gets Drupal 7 views of content entities.
 */
function entity_load(
	string $entity_type,
	array|int|string|false $ids = false,
	array|bool $conditions = [],
	bool $reset = false,
): array|EntityInterface|LegacyEntity|null {
	$loaded = _entity_load($entity_type, $ids, $conditions, $reset);
	$collector = LegacyCacheCollector::current();
	if ($collector !== null) {
		$entities = $loaded instanceof EntityInterface ? [$loaded] : (array) $loaded;
		foreach ($entities as $entity) {
			if ($entity instanceof EntityInterface) {
				$collector->read($entity->getCacheTags());
			}
		}
		// a load that found nothing depends on nothing being there, so any new entity matters
		if ($entities === []) {
			$collector->read(["{$entity_type}_list"]);
		}
	}
	if (!anachron_d7_caller()) {
		return $loaded;
	}
	// drupal 7 code reads ids and bundles off what it loads, so it gets the drupal 7 view
	return is_array($loaded)
		? array_map([LegacyEntity::class, 'wrap'], $loaded)
		: LegacyEntity::wrap($loaded);
}

/**
 * Loads a views result's entities wrapped, since views reads scalar row properties ($node->nid).
 *
 * @param array<int, int|string>|false $ids
 * @param array<string, mixed> $conditions
 */
function anachron_load_row_entities(
	string $entity_type,
	array|int|string|false $ids = false,
	array|bool $conditions = [],
	bool $reset = false,
): array|EntityInterface|LegacyEntity|null {
	$loaded = entity_load($entity_type, $ids, $conditions, $reset);
	if (is_array($loaded)) {
		return array_map([LegacyEntity::class, 'wrap'], $loaded);
	}
	return LegacyEntity::wrap($loaded);
}

function _entity_load(
	string $entity_type,
	array|int|string|false $ids,
	array|bool $conditions,
	bool $reset,
): array|EntityInterface|null {
	if (LegacyEntityTypes::find($entity_type) !== []) {
		$controller = entity_get_controller($entity_type);
		if ($reset) {
			$controller->resetCache(is_array($ids) ? $ids : null);
		}
		$single = is_int($ids) || is_string($ids);
		return $controller->load($single ? [$ids] : $ids, is_array($conditions) ? $conditions : []);
	}
	if (!\Drupal::entityTypeManager()->hasDefinition($entity_type)) {
		CompatibilityRecord::note(
			'entity_load()',
			CompatibilityRecord::REFUSED,
			"$entity_type is not an entity type here, so the load answers nothing",
		);
		return is_int($ids) || is_string($ids) ? null : [];
	}
	$controller = entity_get_controller($entity_type);
	// Drupal 8 took one id and a $reset flag third, and returned one entity or null
	if (is_int($ids) || is_string($ids)) {
		if ($conditions === true || $reset) {
			$controller->resetCache([$ids]);
		}
		return $controller->load($ids);
	}
	$conditions = is_array($conditions) ? $conditions : [];
	if ($reset) {
		$controller->resetCache();
	}
	if ($conditions === []) {
		if ($ids === [] || $ids === false) {
			return $controller->loadMultiple(null);
		}
		// a null id such as user_load(NULL) matches nothing; an empty list would load every entity
		$ids = array_values(array_filter($ids, 'is_scalar'));
		return $ids === [] ? [] : $controller->loadMultiple($ids);
	}
	return $controller->loadByProperties($conditions);
}

/**
 * @return array<string, mixed>
 */
function entity_get_info(?string $entity_type = null): array
{
	$info = new LegacyEntityInfo(
		\Drupal::entityTypeManager(),
		\Drupal::service('entity_type.bundle.info'),
		\Drupal::service('entity_display.repository'),
	);
	$found = $info->get($entity_type);
	if ($entity_type === null) {
		// entity api reads drupal 7's static of this list directly, without calling back here
		$static = &drupal_static(__FUNCTION__);
		$static = $found;
	}
	return $found;
}

/**
 * Orders two items by their `weight` key; an item without one weighs 0, as in Drupal 7.
 */
function drupal_sort_weight(mixed $a, mixed $b): int
{
	$weight = static fn(mixed $item) => is_array($item) && isset($item['weight'])
		? $item['weight']
		: 0;
	return $weight($a) <=> $weight($b);
}

/**
 * Orders two items by their `title` key, ignoring case.
 */
function drupal_sort_title(mixed $a, mixed $b): int
{
	$title = static fn(mixed $item): string => is_array($item)
		? (string) ($item['title'] ?? '')
		: '';
	return strcasecmp($title($a), $title($b));
}

function entity_load_unchanged(string $entity_type, int|string $id): mixed
{
	$controller = entity_get_controller($entity_type);
	if ($controller instanceof EntityStorageInterface) {
		return $controller->loadUnchanged($id);
	}
	$controller->resetCache([$id]);
	$loaded = $controller->load([$id]);
	return reset($loaded) ?: null;
}

function entity_get_controller(string $entity_type): object
{
	$declared = LegacyEntityTypes::find($entity_type);
	if ($declared !== []) {
		return new ($declared['controller class'])($entity_type);
	}
	// @todo should this return the storage or a decorated storage?
	return \Drupal::entityTypeManager()->getStorage($entity_type);
}

/**
 * The `path` and `options` array Drupal 7 returned, or null when the entity has no URI.
 *
 * A declared type answers through its uri callback; a Drupal 11 type answers with the internal
 * path of its canonical link.
 *
 * @return array<string, mixed>|null
 */
function entity_uri(string $entity_type, EntityInterface|stdClass|LegacyEntity $entity): ?array
{
	$entity = LegacyEntity::unwrap($entity);
	$declared = LegacyEntityTypes::find($entity_type);
	if ($declared === []) {
		if (!($entity instanceof EntityInterface) || !$entity->hasLinkTemplate('canonical')) {
			return null;
		}
		return [
			'path' => $entity->toUrl()->getInternalPath(),
			'options' => ['entity_type' => $entity_type, 'entity' => $entity],
		];
	}
	$bundle_key = $declared['entity keys']['bundle'] ?? '';
	$bundle =
		$bundle_key !== '' && isset($entity->$bundle_key) ? $entity->$bundle_key : $entity_type;
	$callback =
		$declared['bundles'][$bundle]['uri callback'] ?? ($declared['uri callback'] ?? null);
	if (!is_string($callback) || !function_exists($callback)) {
		return null;
	}
	$uri = $callback($entity);
	$uri['options']['entity_type'] = $entity_type;
	$uri['options']['entity'] = $entity;
	return $uri;
}

/**
 * @return array{int|string|null, int|string|null, string}
 */
function entity_extract_ids(string $entity_type, ?object $entity): array
{
	$entity = LegacyEntity::unwrap($entity);
	if ($entity === null) {
		return [null, null, $entity_type];
	}
	if (!($entity instanceof EntityInterface)) {
		// an Entity API object keeps its ids under the keys its hook_entity_info declared
		$keys = entity_get_info($entity_type)['entity keys'] ?? [];
		$id = $keys['id'] ?? '';
		$revision = $keys['revision'] ?? '';
		$bundle = $keys['bundle'] ?? '';
		return [
			$id !== '' && isset($entity->$id) ? $entity->$id : null,
			$revision !== '' && isset($entity->$revision) ? $entity->$revision : null,
			$bundle !== '' && !empty($entity->$bundle) ? $entity->$bundle : $entity_type,
		];
	}
	return [
		$entity->id(),
		$entity instanceof RevisionableInterface ? $entity->getRevisionId() : null,
		$entity->bundle(),
	];
}

function entity_language(string $entity_type, ?object $entity): ?string
{
	$entity = LegacyEntity::unwrap($entity);
	if ($entity === null) {
		return null;
	}
	if (!($entity instanceof EntityInterface)) {
		$key = entity_get_info($entity_type)['entity keys']['language'] ?? '';
		return $key !== '' && isset($entity->$key) ? (string) $entity->$key : null;
	}
	$langcode = $entity->language()->getId();
	return $langcode === LanguageInterface::LANGCODE_NOT_SPECIFIED ? null : $langcode;
}

/**
 * @param array<string, mixed>|null $elements
 * @param-out array|null $elements
 * @return array<string, mixed>
 */
function element_children(?array &$elements, bool $sort = false): array
{
	if ($elements === null) {
		return [];
	}
	return Element::children($elements, $sort);
}

function drupal_get_path(string $type, ?string $name): string
{
	// drupal 7 answered an empty path for a theme or module with no name
	if ($name === null || $name === '') {
		return '';
	}
	if (!\Drupal::hasContainer()) {
		$found = IncludeTimePath::find(
			$name,
			debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),
			dirname((string) (new ReflectionClass(DrupalKernel::class))->getFileName(), 5),
		);
		if ($found !== null) {
			return $found;
		}
	}
	$pathResolver = \Drupal::service('extension.path.resolver');
	assert($pathResolver instanceof ExtensionPathResolver);
	return $pathResolver->getPath(
		$type,
		$type === 'module' ? ModuleAliases::resolve($name) : $name,
	);
}

/**
 * Answers the time of the current request, for the delivery rewrite of REQUEST_TIME.
 *
 * A constant freezes at the first request in a process that serves many. With no container, as
 * while a module file is being included, the server value or the clock answers instead.
 */
function anachron_request_time(): int
{
	if (\Drupal::hasContainer()) {
		return (int) \Drupal::time()->getRequestTime();
	}
	return (int) ($_SERVER['REQUEST_TIME'] ?? time());
}

/**
 * Answers the oldest timestamp that still counts as new, for the rewrite of NODE_NEW_LIMIT.
 *
 * Drupal 7 defined the constant as the request time less thirty days, once per request.
 */
function anachron_node_new_limit(): int
{
	return anachron_request_time() - 30 * 24 * 60 * 60;
}

/**
 * Returns a module's hook_schema() definition without the processing Drupal 7 added.
 *
 * The cache table of `system`, which Drupal 7 modules copy for their own cache bins, now comes from
 * the database cache backend, because Drupal 11's `system_schema()` no longer holds it.
 *
 * @return array<string, mixed>
 */
function drupal_get_schema_unprocessed(string $module, ?string $table = null): array
{
	if ($module === 'system' && $table === 'cache') {
		$backend = \Drupal::service('cache.backend.database')->get('cache');
		return $backend->schemaDefinition();
	}
	return drupal_get_module_schema($module, $table);
}

/**
 * @param array<string, mixed> $element
 * @param-out array $element
 * @param string[]|null $children_keys
 */
function drupal_render_children(array &$element, ?array $children_keys = null): string
{
	if ($children_keys === null) {
		$children_keys = Element::children($element);
	}
	$output = '';
	foreach ($children_keys as $key) {
		if (!empty($element[$key])) {
			$output .= drupal_render($element[$key]);
		}
	}
	return $output;
}

/**
 * @param array<string, mixed>|null $elements
 *   Null when the caller passed a key that does not exist, which Drupal 7 rendered as nothing.
 * @param-out array|null $elements
 */
function drupal_render(?array &$elements): MarkupInterface|string
{
	if ($elements === null) {
		return '';
	}
	$renderer = \Drupal::service('renderer');
	assert($renderer instanceof RendererInterface);
	// Drupal 7 code rendered from cron, drush and hooks with no request; core 11 refuses without a context
	if (!$renderer->hasRenderContext()) {
		return $renderer->renderInIsolation($elements);
	}
	return $renderer->render($elements);
}

/**
 * @param array<string, mixed>|mixed $element
 * @return string|mixed
 */
function render(&$element)
{
	if (is_array($element)) {
		$element['#printed'] = false;
		// Drupal 7 assigns #children from #markup on every render; core 11 appends to the old value
		if (isset($element['#markup'])) {
			unset($element['#children']);
		}
		return drupal_render($element);
	}

	// Safe-guard for inappropriate use of render() on flat variables: return
	// the variable as-is.
	return $element;
}

/**
 * The libraries a Drupal 7 module declares in hook_library(), which Drupal 11 does not call.
 *
 * @return array<string, array<string, mixed>>
 */
function anachron_d7_libraries(string $module): array
{
	// attachments are collected before a module handler exists too
	$handler = \Drupal::hasService('module_handler') ? \Drupal::moduleHandler() : null;
	if ($handler === null || !$handler->moduleExists($module)) {
		return [];
	}
	$libraries = $handler->invoke($module, 'library');
	if (!is_array($libraries)) {
		return [];
	}
	$handler->alter('library', $libraries, $module);
	foreach ($libraries as &$library) {
		$library += ['dependencies' => [], 'js' => [], 'css' => []];
	}
	return $libraries;
}

function drupal_add_library(string $module, string $name, ?bool $every_page = null): void
{
	$declared = anachron_d7_libraries($module)[$name] ?? null;
	if ($declared !== null) {
		drupal_process_attached([
			'#attached' => [
				'library' => $declared['dependencies'],
				'js' => $declared['js'],
				'css' => $declared['css'],
			],
		]);
		return;
	}

	$attachment_subscriber = \Drupal::getContainer()->get(AttachmentResponseSubscriber::class);
	assert($attachment_subscriber instanceof AttachmentResponseSubscriber);

	$module = match ($name) {
		'drupal.ajax', 'jquery' => 'core',
		default => $module,
	};

	$library = "$module/$name";

	$attachment_subscriber->addAttachments([
		'library' => [$library],
	]);
}

/**
 * @param array<string, mixed>|string|null $data
 * @param array<string, mixed>|string|null $options
 * @return string[]
 */
function drupal_add_js(array|string|null $data = null, array|string|null $options = null): array
{
	$attachment_subscriber = \Drupal::getContainer()->get(AttachmentResponseSubscriber::class);
	assert($attachment_subscriber instanceof AttachmentResponseSubscriber);

	$options ??= [];
	if (!is_array($options)) {
		$options = ['type' => $options];
	}
	$options += [
		'type' => 'file',
		'requires_jquery' => isset($options['type']) && $options['type'] === 'setting',
		'scope' => 'footer',
		'cache' => true,
		'defer' => false,
		'preprocess' => true,
		'data' => $data,
	];
	$options['preprocess'] = $options['cache'] ? $options['preprocess'] : false;
	switch ($options['type']) {
		case 'setting':
			if (is_array($data)) {
				$attachment_subscriber->addAttachments([
					'drupalSettings' => $data,
				]);
			}
			break;

		case 'inline':
			$attachment_subscriber->addAttachments([
				'js' => [$options],
			]);
			break;

		default:
			if (is_string($data)) {
				$attachment_subscriber->addAttachments([
					'js' => [
						$data => $options,
					],
				]);
			}
	}
	return [];
}

/**
 * @param array<string, mixed>|string|null $options
 * @return string[]
 */
function drupal_add_css(string|null $data = null, array|string|null $options = null)
{
	if ($data === null) {
		return [];
	}

	$attachment_subscriber = \Drupal::getContainer()->get(AttachmentResponseSubscriber::class);
	assert($attachment_subscriber instanceof AttachmentResponseSubscriber);

	if (is_string($options)) {
		$options = ['type' => $options];
	} elseif ($options === null) {
		$options = [];
	}
	$options += [
		'type' => 'file',
		'group' => CSS_DEFAULT,
		'weight' => 0,
		'every_page' => false,
		'media' => 'all',
		'preprocess' => true,
		'data' => $data,
		'browsers' => [],
	];
	$type = $options['type'] ?? 'file';

	// Files with a query string cannot be preprocessed.
	if ($options['type'] === 'file' && $options['preprocess'] && str_contains($data, '?')) {
		$options['preprocess'] = false;
	}

	if ($type === 'inline') {
		$attachment_subscriber->addAttachments([
			'css' => [$options],
		]);
	} elseif ($data) {
		$attachment_subscriber->addAttachments([
			'css' => [
				$data => $options,
			],
		]);
	}
	return [];
}

function drupal_html_class(?string $class): string
{
	// drupal 7 read null as an empty string
	$class = (string) $class;
	return Html::getClass($class);
}

function filter_xss_admin(string $string): string
{
	return Xss::filterAdmin($string);
}

/**
 * @param string[] $allowed_tags
 */
function filter_xss(
	string $string,
	array $allowed_tags = [
		'a',
		'em',
		'strong',
		'cite',
		'blockquote',
		'code',
		'ul',
		'ol',
		'li',
		'dl',
		'dt',
		'dd',
	],
): string {
	return Xss::filter($string, $allowed_tags);
}

function filter_xss_bad_protocol(string $string, bool $decode = true): string
{
	return UrlHelper::filterBadProtocol($string);
}

/**
 * @param array<string|int> $array
 * @return array<string|int, mixed>
 */
function drupal_map_assoc(array $array, ?callable $function = null): array
{
	$array = array_combine($array, $array);
	if ($function !== null) {
		$array = array_map($function, $array);
	}
	return $array;
}

/**
 * @param string[] $filter
 */
function drupal_clean_css_identifier(
	string $identifier,
	array $filter = [
		' ' => '-',
		'_' => '-',
		'/' => '-',
		'[' => '-',
		']' => '',
	],
): string {
	return Html::cleanCssIdentifier($identifier, $filter);
}

/**
 * @param array<int|string, mixed> $array
 * @param-out array $array
 * @param array<int, int|string> $parents
 */
function &drupal_array_get_nested_value(
	array &$array,
	array $parents,
	?bool &$key_exists = null,
): mixed {
	return NestedArray::getValue($array, $parents, $key_exists);
}

/**
 * @param array<int|string, mixed> $array
 * @param-out array $array
 * @param array<int, int|string> $parents
 */
function drupal_array_set_nested_value(
	array &$array,
	array $parents,
	mixed $value,
	bool $force = false,
): void {
	NestedArray::setValue($array, $parents, $value, $force);
}

/**
 * @param array<int|string, mixed> $array
 * @param array<int, int|string> $parents
 */
function drupal_array_nested_key_exists(array $array, array $parents): bool
{
	return NestedArray::keyExists($array, $parents);
}

/**
 * @return array<string, mixed>|false
 */
function drupal_get_library(string $module, ?string $name = null): array|false
{
	$declared = anachron_d7_libraries($module);
	if ($declared !== []) {
		return $name === null ? $declared : $declared[$name] ?? false;
	}
	$libraryDiscovery = \Drupal::service('library.discovery');
	assert($libraryDiscovery instanceof LibraryDiscoveryInterface);
	if ($name !== null) {
		return $libraryDiscovery->getLibraryByName($module, $name);
	}

	return $libraryDiscovery->getLibrariesByExtension($module);
}

/**
 * @return array<int|string, mixed>
 */
function drupal_get_query_array(?string $query): array
{
	// drupal 7 read null as an empty string
	$query = (string) $query;
	parse_str($query, $result);
	return $result;
}

/**
 * @param array<string, mixed> $options
 */
function drupal_goto(string $path = '', array $options = [], int $http_response_code = 302): void
{
	\Drupal::moduleHandler()->alter('drupal_goto', $path, $options, $http_response_code);
	assert(is_string($path) && is_array($options) && is_int($http_response_code));
	$url = \Drupal::pathValidator()->getUrlIfValidWithoutAccessCheck($path);
	if ($url !== false) {
		$url->mergeOptions($options);
		$goto = $url->toString();
		if ($goto instanceof GeneratedUrl) {
			$goto = $goto->getGeneratedUrl();
		}
		$response = new RedirectResponse($goto, $http_response_code);
		throw new EnforcedResponseException($response);
	}
}

function drupal_json_decode(?string $var): mixed
{
	// drupal 7 read null as an empty string
	$var = (string) $var;
	return Json::decode($var);
}

function drupal_json_encode(mixed $var): string
{
	return Json::encode($var);
}

/**
 * @param array<string, mixed>|object $record
 * @param-out array|object $record
 * @param string[] $primary_keys
 */
function drupal_write_record(
	string $table,
	array|object &$record,
	array|string $primary_keys = [],
): int|false {
	if (is_string($primary_keys)) {
		$primary_keys = [$primary_keys];
	}

	$schema = drupal_get_schema($table);
	if (empty($schema)) {
		return false;
	}

	$object = (object) $record;
	$fields = [];

	foreach ($schema['fields'] as $field => $info) {
		if ($info['type'] === 'serial') {
			if (!empty($primary_keys)) {
				continue;
			}
			$serial = $field;
		}
		if (in_array($field, $primary_keys, true)) {
			continue;
		}
		if (!property_exists($object, $field)) {
			continue;
		}
		if (empty($info['serialize'])) {
			$fields[$field] = $object->$field;
		} else {
			$fields[$field] = serialize($object->$field);
		}
		if (isset($object->$field) || !empty($info['not null'])) {
			if ($info['type'] === 'int' || $info['type'] === 'serial') {
				$fields[$field] = (int) $fields[$field];
			} elseif ($info['type'] === 'float') {
				$fields[$field] = (float) $fields[$field];
			} else {
				$fields[$field] = (string) $fields[$field];
			}
		}
	}

	if (empty($fields)) {
		// In Drupal 7 this actually returned `null` which was invalid.
		// But, developers were probably using `!empty` checks, so we are returning `false`.
		return false;
	}

	if (empty($primary_keys)) {
		if (isset($serial) && isset($fields[$serial]) && !$fields[$serial]) {
			unset($fields[$serial]);
		}
		$query = db_insert($table)->fields($fields);
		$return = SAVED_NEW;
	} else {
		$query = db_update($table)->fields($fields);
		foreach ($primary_keys as $key) {
			$query->condition($key, $object->$key);
		}
		$return = SAVED_UPDATED;
	}
	$query_return = $query->execute();
	if ($query_return && isset($serial)) {
		// If the database was not told to return the last insert id, it will be
		// because we already know it.
		if ($return === SAVED_NEW && isset($fields[$serial])) {
			$object->$serial = $fields[$serial];
		} else {
			$object->$serial = DB::get()->lastInsertId();
		}
	} elseif ($query_return === false && count($primary_keys) == 1) {
		$return = false;
	}
	if (empty($primary_keys)) {
		foreach ($schema['fields'] as $field => $info) {
			if (isset($info['default']) && !property_exists($object, $field)) {
				$object->$field = $info['default'];
			}
		}
	}

	// If we began with an array, convert back.
	if (is_array($record)) {
		$record = (array) $object;
	}

	return $return;
}

function drupal_parse_info_file(string $filename): array
{
	return is_file($filename)
		? drupal_parse_info_format((string) file_get_contents($filename))
		: InfoFileFallback::read($filename) ?? [];
}

function drupal_parse_info_format($data): array
{
	$info = [];

	if (
		preg_match_all(
			'
    @^\s*                           # Start at the beginning of a line, ignoring leading whitespace
    ((?:
      [^=;\[\]]|                    # Key names cannot contain equal signs, semi-colons or square brackets,
      \[[^\[\]]*\]                  # unless they are balanced and not nested
    )+?)
    \s*=\s*                         # Key/value pairs are separated by equal signs (ignoring white-space)
    (?:
      ("(?:[^"]|(?<=\\\\)")*")|     # Double-quoted string, which may contain slash-escaped quotes/slashes
      (\'(?:[^\']|(?<=\\\\)\')*\')| # Single-quoted string, which may contain slash-escaped quotes/slashes
      ([^\r\n]*?)                   # Non-quoted string
    )\s*$                           # Stop at the next end of a line, ignoring trailing whitespace
    @msx',
			$data,
			$matches,
			PREG_SET_ORDER,
		)
	) {
		foreach ($matches as $match) {
			// Fetch the key and value string.
			$i = 0;
			foreach (['key', 'value1', 'value2', 'value3'] as $var) {
				$$var = isset($match[++$i]) ? $match[$i] : '';
			}
			$value =
				stripslashes(substr($value1, 1, -1)) .
				stripslashes(substr($value2, 1, -1)) .
				$value3;

			// Parse array syntax.
			$keys = preg_split('/\]?\[/', rtrim($key, ']'));
			$last = array_pop($keys);
			$parent = &$info;

			// Create nested arrays.
			foreach ($keys as $key) {
				if ($key == '') {
					$key = count($parent);
				}
				if (!isset($parent[$key]) || !is_array($parent[$key])) {
					$parent[$key] = [];
				}
				$parent = &$parent[$key];
			}

			// Handle PHP constants.
			if (preg_match('/^\w+$/i', $value) && defined($value)) {
				$value = constant($value);
			}

			// Insert actual value.
			if ($last == '') {
				$last = count($parent);
			}
			$parent[$last] = $value;
		}
	}

	return $info;
}

/**
 * Translates as Drupal 7's t() did, answering a string wherever that prints the same.
 *
 * Drupal 7 code uses the result as an array key, which a markup object cannot be. A string with
 * nothing to escape prints as the markup would, so only a result holding markup stays an object.
 */
function legacy_t(mixed ...$arguments): mixed
{
	$markup = t(...$arguments);
	if (!\Drupal::hasContainer()) {
		return $markup;
	}
	$plain = (string) $markup;
	return strpbrk($plain, '<>&"\'') === false ? $plain : $markup;
}

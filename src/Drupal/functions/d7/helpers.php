<?php

/**
 * @file
 * Drupal 7 functions from no single core file (internal helpers)..
 */

declare(strict_types=1);

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\File\FileExists;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManager;
use Drupal\Core\Url;
use Drupal\field\FieldConfigInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\image\Entity\ImageStyle;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupflare\Anachron\Drupal\Entity\LegacyEntityTypes;
use Drupflare\Anachron\Drupal\Entity\WrappedConfigEntity;
use Drupflare\Anachron\Drupal\Entity\WrappedContentEntity;
use Drupflare\Anachron\Drupal\Field\FieldValidationException;
use Drupflare\Anachron\Drupal\Form\ArrayAccessFormState;
use Drupflare\Anachron\Drupal\Menu\LegacyMenu;
use Drupflare\Anachron\Php\CompatibilityRecord;

/**
 * Loads entities by ID and by property conditions together, as Drupal 7's entity_load() did.
 *
 * Drupal 7 applied the IDs and the conditions at once. Drupal 11's loadByProperties() ignores the
 * IDs, so the two are combined here.
 *
 * @return array<int|string, LegacyEntity|EntityInterface>
 *   The entities keyed by ID. Content entities are wrapped, so a Drupal 7 caller reads scalar
 *   properties such as `$term->name`.
 */
function anachron_d7_load_entities(
	string $entity_type,
	array $ids,
	array $conditions,
	bool $reset = false,
): array {
	$storage = \Drupal::entityTypeManager()->getStorage($entity_type);
	if ($reset) {
		$storage->resetCache($ids === [] ? null : $ids);
	}
	if ($conditions === []) {
		$loaded = $storage->loadMultiple($ids === [] ? null : $ids);
	} else {
		$loaded = $storage->loadByProperties($conditions);
		$loaded = $ids === [] ? $loaded : array_intersect_key($loaded, array_flip($ids));
	}
	return array_map([LegacyEntity::class, 'wrap'], $loaded);
}

/**
 * Returns the translation of an entity in a language, or the entity when no language is given.
 *
 * Null when the value is not a content entity or has no translation in that language. LANGUAGE_NONE
 * is the entity's own language, because Drupal 11 keeps a non-translatable field's values there.
 */
function anachron_d7_translation(mixed $entity, ?string $langcode): ?ContentEntityInterface
{
	$entity = LegacyEntity::unwrap($entity);
	if (!($entity instanceof ContentEntityInterface)) {
		return null;
	}
	if (
		$langcode === null ||
		$langcode === LANGUAGE_NONE ||
		$entity->language()->getId() === $langcode
	) {
		return $entity;
	}
	return $entity->hasTranslation($langcode) ? $entity->getTranslation($langcode) : null;
}

/**
 * Returns the Drupal 7 vid a vocabulary carries, giving it the next free one on first use.
 *
 * Drupal 11 keys vocabularies by machine name. The vid is kept as a third-party setting so Drupal 7
 * code that passes vids keeps resolving the same vocabulary.
 */
function anachron_taxonomy_vid(Vocabulary $vocabulary): int
{
	$vid = $vocabulary->getThirdPartySetting('taxonomy', 'vid');
	if ($vid !== null) {
		return (int) $vid;
	}
	$max = 0;
	foreach (Vocabulary::loadMultiple() as $other) {
		$max = max($max, (int) $other->getThirdPartySetting('taxonomy', 'vid', 0));
	}
	$vid = $max + 1;
	$vocabulary->setThirdPartySetting('taxonomy', 'vid', $vid)->save();
	return $vid;
}

/**
 * Lists a vocabulary's properties the way Drupal 7's taxonomy_vocabulary table named them.
 */
function anachron_taxonomy_vocabulary_object(Vocabulary $vocabulary): stdClass
{
	return (object) [
		'vid' => anachron_taxonomy_vid($vocabulary),
		'name' => $vocabulary->label(),
		'machine_name' => $vocabulary->id(),
		'description' => $vocabulary->getDescription(),
		'hierarchy' => (int) $vocabulary->getThirdPartySetting('taxonomy', 'hierarchy', 0),
		'module' => 'taxonomy',
		'weight' => (int) $vocabulary->get('weight'),
	];
}

/**
 * Finds the vocabulary that carries a Drupal 7 vid, assigning vids on first use.
 *
 * @param int|string $vid
 *   The vid to find.
 *
 * @return \Drupal\taxonomy\Entity\Vocabulary|null
 *   The vocabulary, or null when none has the vid.
 */
function anachron_taxonomy_vocabulary_by_vid(int|string $vid): ?Vocabulary
{
	foreach (Vocabulary::loadMultiple() as $vocabulary) {
		if ((string) anachron_taxonomy_vid($vocabulary) === (string) $vid) {
			return $vocabulary;
		}
	}
	return null;
}

/**
 * Returns the module that provides a node type's hooks, which Drupal 11 keeps as 'node' by default.
 *
 * @param string $type
 *   The node type machine name.
 *
 * @return string
 *   The base module name.
 */
function anachron_d7_node_base(string $type): string
{
	$node_type = NodeType::load($type);
	if ($node_type === null) {
		return 'node';
	}
	// a converted site keeps the base drupal 7 recorded for the type
	$recorded = \Drupal::state()->get('anachron.d7_node_base', [])[$type] ?? 'node';
	return (string) $node_type->getThirdPartySetting('node', 'base', $recorded);
}

/**
 * Copies Drupal 7 property values onto an entity's fields.
 *
 * A value keyed by language is read at LANGUAGE_NONE, or at its first language when that is absent.
 * Names that are not fields, and names listed in $skip, are left alone.
 *
 * @param \Drupal\Core\Entity\ContentEntityInterface $entity
 *   The entity to write to.
 * @param array<string, mixed> $values
 *   The Drupal 7 property values.
 * @param list<string> $skip
 *   Names to leave out.
 */
function anachron_d7_set_fields(ContentEntityInterface $entity, array $values, array $skip): void
{
	foreach ($values as $name => $value) {
		if (in_array($name, $skip, true) || !$entity->hasField($name)) {
			continue;
		}
		if (is_array($value) && $value !== [] && !array_is_list($value)) {
			$value = $value[LANGUAGE_NONE] ?? reset($value);
		}
		$entity->set($name, $value);
	}
}

/**
 * Lists the enabled content languages, as Drupal 7's field_content_languages() did.
 *
 * @return list<string>
 *   The language codes.
 */
function anachron_d7_content_languages(): array
{
	return array_keys(\Drupal::languageManager()->getLanguages());
}

/**
 * Runs a callback with a form state object, copying an array state in and back out.
 *
 * Drupal 7 passed $form_state as an array. Drupal 11 form displays need a FormStateInterface, so an
 * array is copied into an ArrayAccessFormState for the call and its keys are written back after it.
 *
 * @param mixed $form_state
 *   The array or form state object, changed in place when it is an array.
 * @param callable(FormStateInterface): mixed $callback
 *   Receives the form state object.
 *
 * @return mixed
 *   The callback's result.
 */
function anachron_d7_with_form_state(&$form_state, callable $callback): mixed
{
	if ($form_state instanceof FormStateInterface) {
		return $callback($form_state);
	}
	$wrapper = new ArrayAccessFormState();
	foreach ($form_state as $key => $value) {
		$wrapper[$key] = $value;
	}
	$result = $callback($wrapper);
	foreach (array_keys($form_state) as $key) {
		$form_state[$key] = $wrapper[$key];
	}
	return $result;
}

/**
 * Reads the value at a path in Drupal 7 form state, or null when a step is missing.
 *
 * @param mixed $form_state
 *   The form state.
 * @param list<string> $parents
 *   The path of keys.
 *
 * @return mixed
 *   The value, or null when a step is missing.
 */
function anachron_d7_form_state_get($form_state, array $parents): mixed
{
	$node = $form_state;
	foreach ($parents as $key) {
		if (!isset($node[$key])) {
			return null;
		}
		$node = $node[$key];
	}
	return $node;
}

/**
 * Writes the value at a path in Drupal 7 form state, creating the steps that are missing.
 *
 * @param mixed $form_state
 *   The form state, changed in place.
 * @param list<string> $parents
 *   The path of keys.
 * @param mixed $value
 *   The value to store.
 */
function anachron_d7_form_state_set(&$form_state, array $parents, mixed $value): void
{
	$key = array_shift($parents);
	if ($parents === []) {
		$form_state[$key] = $value;
		return;
	}
	$child = $form_state[$key] ?? [];
	anachron_d7_form_state_set($child, $parents, $value);
	$form_state[$key] = $child;
}

/**
 * Returns the path where Drupal 7 kept a field's processing state in $form_state.
 *
 * @param list<string> $parents
 *   The #parents of the form the field lives in.
 * @param string $field_name
 *   The field name.
 * @param string $langcode
 *   The language of the field values.
 *
 * @return list<string>
 *   The path of keys.
 */
function anachron_d7_field_form_state_parents(
	array $parents,
	string $field_name,
	string $langcode,
): array {
	$path = $parents === [] ? [] : array_merge(['#parents'], $parents, ['#fields']);
	return array_merge(['field'], $path, [$field_name, $langcode]);
}

/**
 * Returns the dedicated table Drupal 11 keeps a field in, on the first attached entity type.
 *
 * @param array<string, mixed> $field
 *   The field, as field_info_field() lists it; its bundles name the entity types.
 * @param bool $revision
 *   Whether to name the revision table.
 *
 * @return string|null
 *   The table name, or null when no attached entity type has the field.
 */
function anachron_d7_field_table(array $field, bool $revision): ?string
{
	foreach (array_keys($field['bundles'] ?? []) as $entity_type) {
		$storage = \Drupal::entityTypeManager()->getStorage($entity_type);
		$definitions = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions(
			$entity_type,
		);
		$definition = $definitions[$field['field_name']] ?? null;
		if (!($storage instanceof SqlContentEntityStorage) || $definition === null) {
			continue;
		}
		$mapping = $storage->getTableMapping();
		if (!($mapping instanceof DefaultTableMapping)) {
			continue;
		}
		return $revision
			? $mapping->getDedicatedRevisionTableName($definition)
			: $mapping->getDedicatedDataTableName($definition);
	}
	return null;
}

/**
 * Records that an entity has passed a Drupal 7 preparation stage, and says whether it had before.
 *
 * Drupal 7 kept this as a property on the entity object. Drupal 11 entities do not take dynamic
 * properties, so the mark lives in a weak map keyed by the object.
 *
 * @param object $entity
 *   The entity.
 * @param string $stage
 *   The stage name.
 * @param bool $mark
 *   Whether to record the stage now.
 *
 * @return bool
 *   True when the stage was already recorded.
 */
function anachron_d7_prepare_state(object $entity, string $stage, bool $mark): bool
{
	static $marks = null;
	$marks ??= new WeakMap();
	$stages = $marks[$entity] ?? [];
	if (isset($stages[$stage])) {
		return true;
	}
	if ($mark) {
		$stages[$stage] = true;
		$marks[$entity] = $stages;
	}
	return false;
}

/**
 * Returns a field's values on one language of an entity, as Drupal 7 kept them, or an empty list.
 *
 * @param mixed $entity
 *   The entity.
 * @param string $field_name
 *   The field name.
 * @param string $langcode
 *   The language.
 *
 * @return list<array<string, mixed>>
 *   The items, or an empty list.
 */
function anachron_d7_entity_items(mixed $entity, string $field_name, string $langcode): array
{
	$translation = anachron_d7_translation($entity, $langcode);
	if ($translation === null || !$translation->hasField($field_name)) {
		return [];
	}
	return $translation->get($field_name)->getValue();
}

/**
 * Picks the languages a field value is read in, as Drupal 7's _field_language_suggestion() did.
 *
 * A suggested language that the field is available in is used alone. Otherwise every available
 * language is used.
 *
 * @param list<string> $available
 *   The languages the field is available in.
 * @param mixed $language
 *   The suggested language, or empty.
 *
 * @return list<string>
 *   The languages to read.
 */
function anachron_d7_language_suggestion(array $available, mixed $language): array
{
	if (is_string($language) && $language !== '' && in_array($language, $available, true)) {
		return [$language];
	}
	return $available;
}

if (!class_exists('FieldValidationException', false)) {
	class_alias(FieldValidationException::class, 'FieldValidationException');
}

/**
 * Asks a list field's allowed values callback for its values and whether they may be cached.
 *
 * @param array<string, mixed> $field
 *   The field.
 * @param array<string, mixed>|null $instance
 *   The instance, or null.
 * @param string|null $entity_type
 *   The entity type, or null.
 * @param object|null $entity
 *   The entity, or null.
 *
 * @return array{mixed, bool}
 *   The values, and whether they may be cached.
 */
function anachron_d7_list_values($field, $instance, $entity_type, $entity): array
{
	$function = $field['settings']['allowed_values_function'] ?? null;
	if (empty($function) || !function_exists($function)) {
		return [$field['settings']['allowed_values'] ?? [], true];
	}
	$cacheable = true;
	$args = [$field, $instance, $entity_type, $entity, &$cacheable];
	$values = call_user_func_array($function, $args);
	return [$values, $cacheable];
}

/**
 * Records that a field call cannot store or load the fields of a declared entity type.
 *
 * Drupal 11 writes and loads field values with the entity, so a Drupal 11 type records nothing.
 * A declared type that is not fieldable, or has no integer id column, has no field tables.
 */
function anachron_d7_field_attach_refusal(string $function, string $entity_type): void
{
	if (LegacyEntityTypes::find($entity_type) === []) {
		return;
	}
	CompatibilityRecord::note(
		"$function()",
		CompatibilityRecord::REFUSED,
		"the fields of $entity_type are not stored: the declared type has no field tables",
	);
}

if (!defined('IMAGE_STORAGE_NORMAL')) {
	define('IMAGE_STORAGE_NORMAL', 1);
}

if (!defined('IMAGE_STORAGE_OVERRIDE')) {
	define('IMAGE_STORAGE_OVERRIDE', 2);
}

if (!defined('IMAGE_STORAGE_DEFAULT')) {
	define('IMAGE_STORAGE_DEFAULT', 4);
}

/**
 * Maps a Drupal 7 FILE_EXISTS_* value to the Drupal 11 enum.
 *
 * @param int|FileExists $replace
 *   The Drupal 7 constant, or the enum when a caller already passes it.
 *
 * @return FileExists
 *   The matching case. Unknown values replace, as Drupal 11 maps them.
 */
function _file_d7_exists_mode(int|FileExists $replace): FileExists
{
	if ($replace instanceof FileExists) {
		return $replace;
	}
	return match ($replace) {
		FILE_EXISTS_RENAME => FileExists::Rename,
		FILE_EXISTS_REPLACE => FileExists::Replace,
		FILE_EXISTS_ERROR => FileExists::Error,
		default => FileExists::Replace,
	};
}

/**
 * Returns a Drupal 7 style file object for a managed file entity.
 *
 * @return object
 *   The object with fid, uid, filename, uri, filemime, filesize, status and timestamp.
 */
function _file_d7_object(FileInterface $file): object
{
	return (object) [
		'fid' => (int) $file->id(),
		'uid' => (int) $file->get('uid')->target_id,
		'filename' => $file->getFilename(),
		'uri' => $file->getFileUri(),
		'filemime' => $file->getMimeType(),
		'filesize' => (int) $file->getSize(),
		'status' => (int) $file->get('status')->value,
		'timestamp' => (int) $file->get('changed')->value,
	];
}

/**
 * Returns the managed file entity for a Drupal 7 file object, or null when it has no record.
 */
function _file_d7_entity($file): ?FileInterface
{
	$fid = $file->fid ?? null;
	return $fid === null ? null : File::load($fid);
}

/**
 * Logs a failed image operation the way Drupal 7's effect callbacks did.
 */
function _image_d7_log_failure(string $operation, object $image): void
{
	\Drupal::logger('image')->error(
		'Image ' .
			$operation .
			' failed using the %toolkit toolkit on %path (%mimetype, %dimensions)',
		[
			'%toolkit' => $image->toolkit,
			'%path' => $image->source,
			'%mimetype' => $image->info['mime_type'],
			'%dimensions' => $image->info['width'] . 'x' . $image->info['height'],
		],
	);
}

/**
 * Returns the isid Drupal 7 gave a style. Drupal 11 keys styles by name, so the id is derived.
 */
function _image_d7_isid(string $name): int
{
	return crc32($name);
}

/**
 * Returns the ieid Drupal 7 gave an effect. Drupal 11 keys effects by uuid, so the id is derived.
 */
function _image_d7_ieid(string $uuid): int
{
	return crc32($uuid);
}

/**
 * Finds the image style with a Drupal 7 isid.
 */
function _image_d7_style_by_isid($isid): ?ImageStyle
{
	foreach (ImageStyle::loadMultiple() as $style) {
		if (_image_d7_isid($style->id()) === (int) $isid) {
			return $style;
		}
	}
	return null;
}

/**
 * Returns an image style in the array shape Drupal 7 used.
 *
 * @return array<string, mixed>
 *   The style with name, label, isid, module, storage and effects keyed by ieid.
 */
function _image_d7_style_array(ImageStyle $style): array
{
	$effects = [];
	foreach ($style->getEffects() as $effect) {
		$ieid = _image_d7_ieid($effect->getUuid());
		$effects[$ieid] = [
			'ieid' => $ieid,
			'isid' => _image_d7_isid($style->id()),
			'name' => $effect->getPluginId(),
			'data' => $effect->getConfiguration()['data'] ?? [],
			'weight' => $effect->getWeight(),
			'effect callback' => $effect->getPluginId() . '_effect',
		];
	}
	return [
		'name' => $style->id(),
		'label' => $style->label(),
		'isid' => _image_d7_isid($style->id()),
		'module' => null,
		'storage' => IMAGE_STORAGE_NORMAL,
		'effects' => $effects,
	];
}

/**
 * Converts a Drupal 7 rotate background from its integer color to the hex string Drupal 11 takes.
 */
function _image_d7_background($color)
{
	return is_int($color) ? sprintf('#%06x', $color) : $color;
}

if (!function_exists('_image_d7_filter_keyword')) {
	/**
	 * Turns an anchor keyword into a pixel offset, as Drupal 7's image_filter_keyword() did.
	 *
	 * Drupal 11's image.module defines image_filter_keyword() itself, so this copy has its own name.
	 *
	 * @param string $value
	 *   Top, bottom, left, right, center, or a number.
	 * @param int|float $current_pixels
	 *   The size of the image along that axis.
	 * @param int|float $new_pixels
	 *   The size of the crop along that axis.
	 *
	 * @return int|float|string
	 *   The offset, or the value unchanged when it is not a keyword.
	 */
	function _image_d7_filter_keyword($value, $current_pixels, $new_pixels)
	{
		return match ($value) {
			'top', 'left' => 0,
			'bottom', 'right' => $current_pixels - $new_pixels,
			'center' => $current_pixels / 2 - $new_pixels / 2,
			default => $value,
		};
	}
}

/**
 * Maps a Drupal 7 filter name to its Drupal 11 filter instance.
 *
 * @return array{plugin: string, instance: string, legacy: bool}
 *   The plugin id, the instance id and whether the legacy plugin is used.
 */
function _legacy_filter_plugin(string $name): array
{
	$core = [
		'filter_html',
		'filter_autop',
		'filter_url',
		'filter_htmlcorrector',
		'filter_html_escape',
	];
	if (in_array($name, $core, true)) {
		return ['plugin' => $name, 'instance' => $name, 'legacy' => false];
	}
	return ['plugin' => 'legacy_filter', 'instance' => 'legacy_' . $name, 'legacy' => true];
}

/**
 * Turns configurable language entities into a Drupal 7 language object.
 *
 * The native name comes from core's standard language list and the domain and prefix from the
 * language negotiation settings. Drupal 11 stores no plurals, formula or javascript on a language,
 * so those take Drupal 7's defaults.
 */
function _legacy_language_object(object $language): stdClass
{
	$object = new stdClass();
	$id = (string) ($language instanceof LanguageInterface ? $language->getId() : $language->id());
	$label = $language instanceof LanguageInterface ? $language->getName() : $language->label();
	$object->language = $id;
	$object->name = $label;
	$negotiation = \Drupal::config('language.negotiation');
	$object->native = LanguageManager::getStandardLanguageList()[$id][1] ?? $label;
	$object->direction = $language->getDirection() === 'rtl' ? 1 : 0;
	$object->enabled = !method_exists($language, 'status') || $language->status() ? 1 : 0;
	$object->plurals = 0;
	$object->formula = '';
	$object->domain = (string) $negotiation->get("url.domains.$id");
	$object->prefix = (string) $negotiation->get("url.prefixes.$id");
	$object->weight = (int) $language->getWeight();
	$object->javascript = '';
	return $object;
}

/**
 * Lists the configured languages; a site without the language module has only its default.
 *
 * @return object[]
 *   Language entities, or core language objects without the module.
 */
function _legacy_languages(): array
{
	return \Drupal::moduleHandler()->moduleExists('language')
		? ConfigurableLanguage::loadMultiple()
		: \Drupal::languageManager()->getLanguages();
}

/**
 * Indexes language objects the way Drupal 7's language_list() did.
 *
 * @param stdClass[] $languages
 *   Language objects in weight and name order.
 *
 * @return array
 *   Languages keyed by code, or by the grouped property value.
 */
function _legacy_language_index(array $languages, string $field): array
{
	$indexed = ['language' => []];
	foreach ($languages as $language) {
		$indexed['language'][$language->language] = $language;
	}
	if ($field === 'language') {
		return $indexed['language'];
	}
	$index = [];
	foreach ($indexed['language'] as $language) {
		if (in_array($field, ['enabled', 'weight'], true)) {
			$index[$language->$field][$language->language] = $language;
		} else {
			$index[$language->$field] = $language;
		}
	}
	return $index;
}

/**
 * Maps the role keys of a Drupal 7 user to Drupal 11 role IDs.
 *
 * Drupal 7's anonymous (1) and authenticated (2) roles are implicit in Drupal 11,
 * so they are left out.
 *
 * @param array $roles
 *   Role keys (IDs or numbers), with names as values.
 *
 * @return string[]
 *   The Drupal 11 role IDs.
 */
function _legacy_user_role_ids(array $roles): array
{
	$ids = [];
	foreach (array_keys($roles) as $rid) {
		if (in_array((string) $rid, ['1', '2', 'anonymous', 'authenticated'], true)) {
			continue;
		}
		$ids[] = (string) $rid;
	}
	return $ids;
}

/**
 * Makes a Drupal 11 role ID from a Drupal 7 role name, and keeps it unique.
 *
 * @param \Drupal\Core\Config\Entity\ConfigEntityStorageInterface $storage
 *   The role storage.
 */
function _legacy_role_machine_name(string $name, object $storage): string
{
	$base = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($name)), '_');
	$base = substr($base !== '' ? $base : 'role', 0, 56);
	$id = $base;
	for ($n = 2; $storage->load($id) !== null; $n++) {
		$id = $base . '_' . $n;
	}
	return $id;
}

/**
 * Maps path conditions from Drupal 7 names to path_alias field names.
 *
 * @return array<string, mixed>
 *   Path_alias conditions keyed by field name.
 */
function _legacy_path_properties(array $conditions): array
{
	$properties = [];
	foreach ($conditions as $field => $value) {
		$key = match ($field) {
			'pid' => 'id',
			'source' => 'path',
			'language' => 'langcode',
			default => $field,
		};
		$properties[$key] = match ($field) {
			'source', 'alias' => '/' . ltrim((string) $value, '/'),
			default => $value,
		};
	}
	return $properties;
}

/**
 * Turns a path_alias entity into a Drupal 7 alias array.
 *
 * @return array{source: string, alias: string, pid: int, language: string}
 *   The alias as a Drupal 7 path array.
 */
function _legacy_path_array(object $entity): array
{
	return [
		'source' => ltrim($entity->getPath(), '/'),
		'alias' => ltrim($entity->getAlias(), '/'),
		'pid' => (int) $entity->id(),
		'language' => $entity->language()->getId(),
	];
}

/**
 * Returns whether a blog owner has a published blog node the user may see.
 *
 * @param \Drupal\Core\Session\AccountInterface $account
 *   The blog owner.
 *
 * @return bool
 *   True when a matching node exists.
 */
function _anachron_d7_blog_post_exists($account)
{
	return (bool) \Drupal::entityQuery('node')
		->accessCheck(true)
		->condition('type', 'blog')
		->condition('uid', $account->id())
		->condition('status', 1)
		->range(0, 1)
		->execute();
}

/**
 * Returns the tablesort name of the current sort column, as tablesort_get_order() did.
 *
 * @param array $headers
 *   The table header in the theme_table() format.
 *
 * @return array
 *   The 'name' and 'sql' keys of the sort column.
 */
function _anachron_d7_tablesort_order($headers)
{
	$order = \Drupal::request()->query->get('order', '');
	foreach ($headers as $header) {
		if (is_array($header)) {
			if (isset($header['data']) && $order == $header['data']) {
				$default = $header;
				break;
			}

			if (
				empty($default) &&
				isset($header['sort']) &&
				($header['sort'] == 'asc' || $header['sort'] == 'desc')
			) {
				$default = $header;
			}
		}
	}

	if (!isset($default)) {
		$default = reset($headers);
		if (!is_array($default)) {
			$default = ['data' => $default];
		}
	}

	$default += ['data' => null, 'field' => null];
	return ['name' => $default['data'], 'sql' => $default['field']];
}

/**
 * Returns the sort direction, as tablesort_get_sort() did.
 *
 * @param array $headers
 *   The table header in the theme_table() format.
 *
 * @return string
 *   'asc' or 'desc'.
 */
function _anachron_d7_tablesort_sort($headers)
{
	$sort = \Drupal::request()->query->get('sort');
	if ($sort !== null) {
		return strtolower((string) $sort) == 'desc' ? 'desc' : 'asc';
	}

	$ts = _anachron_d7_tablesort_order($headers);
	foreach ($headers as $header) {
		if (
			is_array($header) &&
			isset($header['data']) &&
			$header['data'] == $ts['name'] &&
			isset($header['sort'])
		) {
			return $header['sort'];
		}
	}
	return 'asc';
}

/**
 * Flattens option keys into $return, as _form_options_flatten() did.
 *
 * @param array $array
 *   The options.
 * @param array $return
 *   The accumulated option keys.
 */
function _anachron_d7_form_options_flatten($array, array &$return): void
{
	foreach ($array as $key => $value) {
		if (is_object($value) && isset($value->option)) {
			_anachron_d7_form_options_flatten($value->option, $return);
		} elseif (is_array($value)) {
			_anachron_d7_form_options_flatten($value, $return);
		} else {
			$return[$key] = 1;
		}
	}
}

/**
 * Merges the #attached arrays of an element and its children, as drupal_render_collect_attached() did.
 *
 * @param array $elements
 *   The render array.
 * @param bool $children
 *   Whether to include the children's attachments.
 *
 * @return array
 *   The merged #attached array.
 */
function _anachron_d7_collect_attached(array $elements, bool $children): array
{
	$attached = $elements['#attached'] ?? [];
	if ($children) {
		foreach (element_children($elements) as $key) {
			foreach (_anachron_d7_collect_attached($elements[$key], true) as $type => $items) {
				$attached[$type] = array_merge($attached[$type] ?? [], $items);
			}
		}
	}
	return $attached;
}

/**
 * Copies a Drupal 7 form state array onto the form state object the form layer builds with.
 *
 * Input, values, storage, build info and the flags D7 callers set are carried over. Other keys
 * stay with the caller's array.
 *
 * @param array $state_array
 *   The Drupal 7 form state.
 *
 * @return \Drupflare\Anachron\Drupal\Form\ArrayAccessFormState
 *   The form state object.
 */
function _anachron_d7_form_state_object(array $state_array): ArrayAccessFormState
{
	$state = new ArrayAccessFormState();
	$state->setUserInput($state_array['input'] ?? []);
	$state->setValues($state_array['values'] ?? []);
	$state->setStorage($state_array['storage'] ?? []);
	$state->setBuildInfo($state_array['build_info'] ?? []);
	$state->setRebuild((bool) ($state_array['rebuild'] ?? false));
	$state->setProgrammed((bool) ($state_array['programmed'] ?? false));
	$state->setAlwaysProcess((bool) ($state_array['always_process'] ?? false));
	$state->disableRedirect((bool) ($state_array['no_redirect'] ?? false));
	if (isset($state_array['process_input'])) {
		$state->setProcessInput((bool) $state_array['process_input']);
	}
	return $state;
}

/**
 * Returns the Drupal 7 form state array for a form state object.
 *
 * A redirect set during submission comes back as its path. Other keys of $state_array are kept.
 *
 * @param \Drupal\Core\Form\FormStateInterface $state
 *   The form state object.
 * @param array $state_array
 *   The Drupal 7 form state array to update.
 *
 * @return array
 *   The updated Drupal 7 form state array.
 */
function _anachron_d7_form_state_array(FormStateInterface $state, array $state_array): array
{
	$redirect = $state->getRedirect();
	return array_replace(
		$state_array,
		[
			'values' => $state->getValues(),
			'input' => $state->getUserInput(),
			'storage' => $state->getStorage(),
			'build_info' => $state->getBuildInfo(),
			'submitted' => $state->isSubmitted(),
			'executed' => $state->isExecuted(),
			'rebuild' => $state->isRebuilding(),
			'programmed' => $state->isProgrammed(),
			'process_input' => $state->isProcessingInput(),
			'no_redirect' => $state->isRedirectDisabled(),
			'cache' => $state->isCached(),
		],
		$redirect instanceof Url ? ['redirect' => $redirect->toString()] : [],
	);
}

/**
 * Returns the profile category labels, the labels of the field groups on the default user form display.
 *
 * @return string[]
 *   The labels in config order.
 */
function _anachron_d7_profile_category_labels(): array
{
	$groups =
		\Drupal::config('core.entity_form_display.user.default')->get(
			'third_party_settings.field_group',
		) ?? [];
	return array_values(array_map(fn(array $group): string => (string) $group['label'], $groups));
}

if (!function_exists('_anachron_d7_form_error')) {
	/**
	 * Returns the form error for the element or its nearest parent, as Drupal 7's form_get_error() did.
	 *
	 * @param array $element
	 *   The form element with #parents.
	 *
	 * @return string|null
	 *   The error message, or null.
	 */
	function _anachron_d7_form_error(array $element)
	{
		$errors = form_get_errors() ?? [];
		$parents = [];
		foreach ($element['#parents'] as $parent) {
			$parents[] = $parent;
			$key = implode('][', $parents);
			if (isset($errors[$key])) {
				return $errors[$key];
			}
		}
		return null;
	}
}

if (!function_exists('_anachron_d7_delete_stale_files')) {
	/**
	 * Deletes the files in a directory that are older than drupal_stale_file_threshold.
	 *
	 * @param string $directory
	 *   The stream URI of the directory to scan.
	 */
	function _anachron_d7_delete_stale_files(string $directory)
	{
		$fileSystem = \Drupal::service('file_system');
		$threshold = variable_get('drupal_stale_file_threshold', 2592000);
		$now = \Drupal::time()->getRequestTime();
		foreach (array_keys($fileSystem->scanDirectory($directory, '/.*/')) as $uri) {
			if ($now - filemtime($uri) > $threshold) {
				$fileSystem->delete($uri);
			}
		}
	}
}

if (!function_exists('_anachron_d7_theme_access')) {
	/**
	 * Tells whether one theme record is enabled or is the admin theme.
	 *
	 * @param object $theme
	 *   The theme record.
	 *
	 * @return bool
	 *   True when the theme is accessible.
	 */
	function _anachron_d7_theme_access($theme)
	{
		$adminTheme = \Drupal::config('system.theme')->get('admin');
		return !empty($theme->status) || ($adminTheme && $theme->name == $adminTheme);
	}
}

if (!function_exists('_anachron_d7_last_caller')) {
	/**
	 * Returns the frame that raised an error, as Drupal 7's _drupal_get_last_caller() did.
	 *
	 * @param array $backtrace
	 *   The frames, with the throwing line first.
	 *
	 * @return array
	 *   The frame, with function set to the calling function.
	 */
	function _anachron_d7_last_caller(array $backtrace)
	{
		$blacklist = ['debug', '_drupal_error_handler', '_drupal_exception_handler'];
		while (
			($backtrace && !isset($backtrace[0]['line'])) ||
			(isset($backtrace[1]['function']) && in_array($backtrace[1]['function'], $blacklist))
		) {
			array_shift($backtrace);
		}

		$call = $backtrace[0];
		if (isset($backtrace[1])) {
			if (isset($backtrace[1]['class'])) {
				$call['function'] =
					$backtrace[1]['class'] .
					$backtrace[1]['type'] .
					$backtrace[1]['function'] .
					'()';
			} else {
				$call['function'] = $backtrace[1]['function'] . '()';
			}
		} else {
			$call['function'] = 'main()';
		}
		return $call;
	}
}

if (!function_exists('_anachron_d7_ajax_verification_header')) {
	/**
	 * Sends the header that tells ajax.js the response body is safe to process, once per request.
	 */
	function _anachron_d7_ajax_verification_header()
	{
		$added = &drupal_static(__FUNCTION__);
		if (empty($added)) {
			drupal_add_http_header('X-Drupal-Ajax-Token', '1');
			$added = true;
		}
	}
}

if (!function_exists('_anachron_d7_ajax_prepare_response')) {
	/**
	 * Turns a page callback result into a list of Ajax commands, as Drupal 7's ajax_prepare_response() did.
	 *
	 * @param mixed $pageCallbackResult
	 *   A menu status, an ajax render array, or markup or a render array to insert.
	 *
	 * @return array
	 *   The commands.
	 */
	function _anachron_d7_ajax_prepare_response($pageCallbackResult)
	{
		$commands = [];
		if ($pageCallbackResult === null) {
			return $commands;
		}
		if (is_int($pageCallbackResult)) {
			switch ($pageCallbackResult) {
				case MENU_NOT_FOUND:
					$commands[] = ajax_command_alert(
						(string) t('The requested page could not be found.'),
					);
					break;

				case MENU_ACCESS_DENIED:
					$commands[] = ajax_command_alert(
						(string) t('You are not authorized to access this page.'),
					);
					break;

				case MENU_SITE_OFFLINE:
					$commands[] = ajax_command_alert(
						filter_xss_admin(
							variable_get(
								'maintenance_mode_message',
								t(
									'@site is currently under maintenance. We should be back shortly. Thank you for your patience.',
									['@site' => variable_get('site_name', 'Drupal')],
								),
							),
						),
					);
					break;
			}
		} elseif (
			is_array($pageCallbackResult) &&
			isset($pageCallbackResult['#type']) &&
			$pageCallbackResult['#type'] == 'ajax'
		) {
			$pageCallbackResult += element_info('ajax');
			$error = $pageCallbackResult['#error'];
			if (isset($error) && $error !== false) {
				if (empty($error) || $error === true) {
					$error = t(
						'An error occurred while handling the request: The server received invalid input.',
					);
				}
				$commands[] = ajax_command_alert($error);
			} else {
				$commands = $pageCallbackResult['#commands'];
			}
		} else {
			$html = is_string($pageCallbackResult)
				? $pageCallbackResult
				: drupal_render($pageCallbackResult);
			$commands[] = ajax_command_insert(null, $html);
			$commands[] = ajax_command_prepend(null, (string) theme('status_messages'));
		}
		return $commands;
	}
}

if (!function_exists('_anachron_d7_html_to_mail_urls')) {
	/**
	 * Keeps the URLs of links for footnotes and returns the link label, as Drupal 7 did.
	 *
	 * Used as the callback of drupal_html_to_text(). Relative URLs are made absolute.
	 *
	 * @param array|null $match
	 *   The preg_replace_callback() match of one link.
	 * @param bool $reset
	 *   Whether to clear the stored URLs.
	 *
	 * @return string|array|null
	 *   The label with its footnote number, or the stored URLs.
	 */
	function _anachron_d7_html_to_mail_urls($match = null, $reset = false)
	{
		static $urls = [];
		static $regexp;

		if ($reset) {
			$urls = [];
			return null;
		}
		$request = \Drupal::request();
		$basePath = $request->getBasePath() . '/';
		$baseUrl = $request->getSchemeAndHttpHost() . $request->getBasePath();
		if (empty($regexp)) {
			$regexp = '@^' . preg_quote($basePath, '@') . '@';
		}
		if ($match) {
			[, , $url, $label] = $match;
			$urls[] = strpos($url, '://') ? $url : preg_replace($regexp, $baseUrl . '/', $url);
			return $label . ' [' . count($urls) . ']';
		}
		return $urls;
	}
}

if (!function_exists('_anachron_d7_html_to_text_pad')) {
	/**
	 * Pads the last line of text with a character up to 79 columns, as Drupal 7 did.
	 *
	 * @param string $text
	 *   The text, ending in a newline.
	 * @param string $pad
	 *   The padding character.
	 * @param string $prefix
	 *   Text placed before the padding.
	 *
	 * @return string
	 *   The padded text.
	 */
	function _anachron_d7_html_to_text_pad($text, $pad, $prefix = '')
	{
		$text = substr($text, 0, -1);
		if (($p = strrpos($text, "\n")) === false) {
			$p = -1;
		}
		$n = max(0, 79 - (strlen($text) - $p) - strlen($prefix));
		return $text . $prefix . str_repeat($pad, $n) . "\n";
	}
}

if (!function_exists('_anachron_d7_html_to_text_clean')) {
	/**
	 * Replaces the indentation characters other than quote markers with spaces, as Drupal 7 did.
	 *
	 * @param string $indent
	 *   The indentation.
	 *
	 * @return string
	 *   The indentation with spaces.
	 */
	function _anachron_d7_html_to_text_clean($indent)
	{
		return preg_replace('/[^>]/', ' ', $indent);
	}
}

if (!function_exists('_anachron_d7_wrap_mail')) {
	/**
	 * Wraps text for mail with an indent, as Drupal 7's drupal_wrap_mail() did.
	 *
	 * @param string $text
	 *   The text to wrap.
	 * @param string $indent
	 *   The indentation of the first line and the wrapped lines.
	 *
	 * @return string
	 *   The wrapped text.
	 */
	function _anachron_d7_wrap_mail($text, $indent = '')
	{
		$text = str_replace("\r", '', $text);

		$cleanIndent = _anachron_d7_html_to_text_clean($indent);
		$soft = strpos($cleanIndent, ' ') === false;

		if (strpos($text, "\n") !== false) {
			$text = preg_replace('/(?(?<!^--) +\n|  +\n)/m', "\n", $text);
			$lines = explode("\n", $text);
			array_walk($lines, '_anachron_d7_wrap_mail_line', [
				'soft' => $soft,
				'length' => strlen($indent),
			]);
			$text = implode("\n", $lines);
		} else {
			_anachron_d7_wrap_mail_line($text, 0, ['soft' => $soft, 'length' => strlen($indent)]);
		}

		$text = preg_replace('/^ +\n/m', "\n", $text);
		$text = preg_replace('/^(>| |From)/m', ' $1', $text);
		return $indent . substr(preg_replace('/^/m', $cleanIndent, $text), strlen($indent));
	}
}

if (!function_exists('_anachron_d7_wrap_mail_line')) {
	/**
	 * Wraps one line of mail text at 77 columns, as Drupal 7's _drupal_wrap_mail_line() did.
	 *
	 * @param string $line
	 *   The line, changed in place.
	 * @param int $key
	 *   Ignored. The array_walk() key.
	 * @param array $values
	 *   The soft flag and the indent length.
	 */
	function _anachron_d7_wrap_mail_line(&$line, $key, $values)
	{
		$break = $values['soft'] ? " \n" : "\n";
		$line = wordwrap($line, 77 - $values['length'], $break);
		$line = wordwrap($line, 996 - $values['length'], $break, true);
	}
}

if (!function_exists('_anachron_d7_theme_table_cell')) {
	/**
	 * Returns the td or th markup of one table cell, as Drupal 7's _theme_table_cell() did.
	 *
	 * @param array|string $cell
	 *   The cell content, or an array with data, header and attributes.
	 * @param bool $header
	 *   Whether the cell is a header cell.
	 *
	 * @return string
	 *   The cell markup.
	 */
	function _anachron_d7_theme_table_cell($cell, $header = false)
	{
		$attributes = '';
		if (is_array($cell)) {
			$data = $cell['data'] ?? '';
			if (is_array($data)) {
				$data = drupal_render($data);
			}
			$header = $header || isset($cell['header']);
			unset($cell['data'], $cell['header']);
			$attributes = drupal_attributes($cell);
		} else {
			$data = $cell;
		}

		return $header ? "<th$attributes>$data</th>" : "<td$attributes>$data</td>";
	}
}

/**
 * Returns the Drupal 11 entity behind a Drupal 7 style value, or null.
 *
 * Drupal 7 callers receive node, term and comment objects. Anachron hands them out wrapped, so the
 * wrapper is opened to reach the entity. Plain entities are returned as they are.
 */
function anachron_d7_entity_of(mixed $value): ?EntityInterface
{
	if ($value instanceof EntityInterface) {
		return $value;
	}
	if ($value instanceof LegacyEntity) {
		return LegacyEntity::unwrap($value);
	}
	if ($value instanceof WrappedContentEntity || $value instanceof WrappedConfigEntity) {
		return (fn() => $this->entity)->call($value);
	}
	return null;
}

/**
 * Records a Drupal 7 call that this port answers without reproducing its behavior.
 *
 * The caller still gets a value, so a refusal never stops the request.
 */
function anachron_d7_refuse_call(string $function, string $detail): void
{
	CompatibilityRecord::note("$function()", CompatibilityRecord::REFUSED, $detail);
}

/**
 * Tells whether a Drupal 7 field item holds no value, ignoring keys that start with an underscore.
 *
 * Used when a field's module has no field_is_empty() hook, which is the case for every field type
 * Drupal 11 provides as a plugin.
 */
function anachron_d7_item_is_empty(mixed $item): bool
{
	if (!is_array($item)) {
		return $item === null || $item === '';
	}
	foreach ($item as $key => $value) {
		if (str_starts_with((string) $key, '_')) {
			continue;
		}
		if ($value !== null && $value !== '' && $value !== []) {
			return false;
		}
	}
	return true;
}

/**
 * Lists the comment field names on an entity's bundle.
 *
 * @return list<string>
 *   The machine names of the comment fields.
 */
function anachron_d7_comment_fields(EntityInterface $entity): array
{
	$definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions(
		$entity->getEntityTypeId(),
		$entity->bundle(),
	);
	$names = [];
	foreach ($definitions as $name => $definition) {
		if ($definition->getType() === 'comment') {
			$names[] = (string) $name;
		}
	}
	return $names;
}

/**
 * Reads one setting of a bundle's comment field, or the Drupal 7 default when the field has no config.
 */
function anachron_d7_comment_setting(
	EntityInterface $entity,
	string $field,
	string $key,
	mixed $default,
): mixed {
	$config = \Drupal::entityTypeManager()
		->getStorage('field_config')
		->load($entity->getEntityTypeId() . '.' . $entity->bundle() . '.' . $field);
	if (!($config instanceof FieldConfigInterface)) {
		return $default;
	}
	return $config->getSetting($key) ?? $default;
}

/**
 * Returns the node entity behind a Drupal 7 style node value.
 *
 * A plain object (a Drupal 7 caller's stdClass node) is loaded by its nid.
 */
function anachron_d7_node_entity(mixed $node): ?NodeInterface
{
	$entity = anachron_d7_entity_of($node);
	if ($entity === null && is_object($node) && isset($node->nid)) {
		$entity = \Drupal::entityTypeManager()->getStorage('node')->load($node->nid);
	}
	return $entity instanceof NodeInterface ? $entity : null;
}

/**
 * Returns the menu link IDs of a book link and everything below it.
 *
 * @return list<int>
 *   The menu link IDs, starting with the given one.
 */
function anachron_d7_book_subtree(int $mlid): array
{
	$all = [$mlid];
	$frontier = [$mlid];
	while ($frontier !== []) {
		$frontier = array_map(
			'intval',
			db_select('menu_links', 'ml')
				->fields('ml', ['mlid'])
				->condition('plid', $frontier, 'IN')
				->execute()
				->fetchCol(),
		);
		$all = array_merge($all, $frontier);
	}
	return $all;
}

/**
 * Packs a red, green and blue channel into the truecolor index GD returns for a truecolor image.
 */
function _anachron_d7_color_index(int $red, int $green, int $blue): int
{
	return ($red << 16) | ($green << 8) | $blue;
}

/**
 * Returns the decoded config/install file that ships an image style, or null when none does.
 *
 * @return array<string, mixed>|null
 *   The decoded config, or null.
 */
function _anachron_d7_image_style_default(string $name): ?array
{
	$file_name = $name . '.yml';
	foreach (\Drupal::service('extension.list.module')->getList() as $extension) {
		$path = \Drupal::root() . '/' . $extension->getPath() . '/config/install/' . $file_name;
		if (is_file($path)) {
			return Yaml::decode(file_get_contents($path));
		}
	}
	return null;
}

/**
 * Deletes the derivative of a file field item and the managed file when nothing else uses it.
 *
 * @return bool
 *   True when the field record may be removed, as Drupal 7's file_field_delete_file() returned.
 */
function _anachron_d7_file_field_delete_file($item, string $entity_type, $id, int $count = 1): bool
{
	$file = (object) $item;
	$file_usage = file_usage_list($file);
	if (($file->status ?? 0) == 0 || !empty($file_usage['file'])) {
		file_usage_delete($file, 'file', $entity_type, $id, $count);
		return (bool) file_delete($file);
	}
	return true;
}

/**
 * Returns the managed file ids an entity's field held, read from the stored entity.
 *
 * @return int[]
 *   The file ids, in the order the field stored them.
 */
function _anachron_d7_original_field_fids(object $original, string $field_name): array
{
	if (!$original->hasField($field_name)) {
		return [];
	}
	$fids = [];
	foreach ($original->get($field_name)->getValue() as $value) {
		if (isset($value['target_id'])) {
			$fids[] = (int) $value['target_id'];
		}
	}
	return $fids;
}

/**
 * Element validator for an image effect's integer width or height.
 */
function _anachron_d7_image_effect_integer_validate($element, &$form_state): void
{
	$value = empty($element['#allow_negative'])
		? $element['#value']
		: preg_replace('/^-/', '', $element['#value']);
	if ($element['#value'] != '' && (!is_numeric($value) || intval($value) <= 0)) {
		if (empty($element['#allow_negative'])) {
			form_error(
				$element,
				(string) t('!name must be an integer.', ['!name' => $element['#title']]),
			);
		} else {
			form_error(
				$element,
				(string) t('!name must be a positive integer.', ['!name' => $element['#title']]),
			);
		}
	}
}

/**
 * Element validator that rejects a scale effect with neither a width nor a height.
 */
function _anachron_d7_image_effect_scale_validate($element, &$form_state): void
{
	if (empty($element['width']['#value']) && empty($element['height']['#value'])) {
		form_error($element, (string) t('Width and height can not both be blank.'));
	}
}

/**
 * Element validator for an image field resolution, given as WIDTHxHEIGHT.
 */
function _anachron_d7_image_field_resolution_validate($element, &$form_state): void
{
	if (!empty($element['x']['#value']) || !empty($element['y']['#value'])) {
		foreach (['x', 'y'] as $dimension) {
			$value = $element[$dimension]['#value'];
			if (!is_numeric($value)) {
				form_error(
					$element[$dimension],
					(string) t('Height and width values must be numeric.'),
				);
				return;
			}
			if (intval($value) == 0) {
				form_error(
					$element[$dimension],
					(string) t(
						'Both a height and width value must be specified in the !name field.',
						['!name' => $element['#title']],
					),
				);
				return;
			}
		}
		form_set_value(
			$element,
			intval($element['x']['#value']) . 'x' . intval($element['y']['#value']),
			$form_state,
		);
	} else {
		form_set_value($element, '', $form_state);
	}
}

if (!function_exists('_anachron_d7_translate')) {
	/**
	 * Translates a string through the translation service, as Drupal 7's t() did.
	 *
	 * @param string $string
	 *   The source string.
	 * @param array $args
	 *   Placeholder replacements.
	 *
	 * @return string
	 *   The translated string.
	 */
	function _anachron_d7_translate($string, array $args = [])
	{
		return (string) \Drupal::translation()->translate($string, $args);
	}
}

if (!function_exists('_anachron_d7_menu_navigation_links')) {
	/**
	 * Returns one level of a menu as links, as Drupal 7's menu_navigation_links() did.
	 *
	 * @param string $menu_name
	 *   The Drupal 7 menu name.
	 * @param int $level
	 *   The depth to start at, counted through the active trail.
	 *
	 * @return array
	 *   Links keyed by 'menu-MLID', with an 'active-trail' class where it applies.
	 */
	function _anachron_d7_menu_navigation_links($menu_name, $level = 0)
	{
		if (empty($menu_name)) {
			return [];
		}
		$tree = menu_tree_page_data($menu_name, $level + 1);
		while ($level-- > 0 && $tree) {
			while ($item = array_shift($tree)) {
				if ($item['link']['in_active_trail']) {
					$tree = empty($item['below']) ? [] : $item['below'];
					break;
				}
			}
		}

		$router_item = menu_get_item();
		$current_path = ltrim(\Drupal::service('path.current')->getPath(), '/');
		$links = [];
		foreach ($tree as $item) {
			if ($item['link']['access'] && !$item['link']['hidden']) {
				$class = '';
				$l = $item['link']['localized_options'];
				$l['href'] = $item['link']['href'];
				$l['title'] = $item['link']['title'];
				if ($item['link']['in_active_trail']) {
					$class = ' active-trail';
					$l['attributes']['class'][] = 'active-trail';
				}
				if (
					$item['link']['href'] == ($router_item['tab_root_href'] ?? null) &&
					$item['link']['href'] != $current_path
				) {
					$l['attributes']['class'][] = 'active';
				}
				$links['menu-' . $item['link']['mlid'] . $class] = $l;
			}
		}
		return $links;
	}
}

if (!function_exists('_anachron_d7_local_tasks_level')) {
	/**
	 * Returns the local tasks of the current route at one level, from the Drupal 11 task manager.
	 *
	 * @param int $level
	 *   The task level, 0 for primary and 1 for secondary tabs.
	 *
	 * @return array
	 *   The 'tabs' render array and its 'count' of tabs.
	 */
	function _anachron_d7_local_tasks_level($level = 0)
	{
		$route = \Drupal::routeMatch()->getRouteName();
		$tasks = \Drupal::service('plugin.manager.menu.local_task')->getLocalTasks($route, $level);
		$tabs = $tasks['tabs'] ?? [];
		return [
			'tabs' => $tabs,
			'count' => count(array_filter(array_keys($tabs), 'is_int')),
		];
	}
}

if (!function_exists('_anachron_d7_menu_parent_depth_limit')) {
	/**
	 * Returns the deepest level a menu item can be moved to, as Drupal 7's did.
	 *
	 * @param array $item
	 *   The menu link.
	 *
	 * @return int
	 *   The deepest level the item can take, counted from one.
	 */
	function _anachron_d7_menu_parent_depth_limit($item)
	{
		$below =
			$item['mlid'] && $item['has_children'] ? LegacyMenu::childrenRelativeDepth($item) : 0;
		return LegacyMenu::MAX_DEPTH - 1 - $below;
	}
}

if (!function_exists('_anachron_d7_account_roles')) {
	/**
	 * Returns an account's roles as role ID to label, the shape Drupal 7's $account->roles had.
	 *
	 * @param object $account
	 *   The user account.
	 *
	 * @return string[]
	 *   Labels keyed by role ID.
	 */
	function _anachron_d7_account_roles($account)
	{
		return array_intersect_key(user_roles(), array_flip($account->getRoles()));
	}
}

if (!function_exists('_anachron_d7_language_method')) {
	/**
	 * Maps a Drupal 7 negotiation provider ID to its Drupal 11 method ID.
	 *
	 * @param string $provider_id
	 *   The Drupal 7 provider ID.
	 *
	 * @return string
	 *   The Drupal 11 method ID, or the input when there is no mapping.
	 */
	function _anachron_d7_language_method($provider_id)
	{
		return [
			'locale-url' => 'language-url',
			'locale-session' => 'language-session',
			'locale-user' => 'language-user',
			'locale-browser' => 'language-browser',
			'language-default' => 'language-selected',
		][$provider_id] ?? $provider_id;
	}
}

if (!function_exists('_anachron_d7_language_type')) {
	/**
	 * Maps a Drupal 7 language type name to its Drupal 11 type name.
	 *
	 * @param string $type
	 *   The Drupal 7 type name.
	 *
	 * @return string
	 *   The Drupal 11 type name, or the input when there is no mapping.
	 */
	function _anachron_d7_language_type($type)
	{
		return ['language' => LanguageInterface::TYPE_INTERFACE][$type] ?? $type;
	}
}

if (!function_exists('_anachron_d7_filter_dom_escape_cdata')) {
	/**
	 * Wraps the CDATA sections of an element in comments, as Drupal 7's filter code did.
	 *
	 * @param \DOMDocument $dom_document
	 *   The document.
	 * @param \DOMElement $dom_element
	 *   The element that may hold CDATA sections.
	 * @param string $comment_start
	 *   The comment start marker.
	 * @param string $comment_end
	 *   The comment end marker.
	 */
	function _anachron_d7_filter_dom_escape_cdata(
		$dom_document,
		$dom_element,
		$comment_start = '//',
		$comment_end = '',
	) {
		foreach ($dom_element->childNodes as $node) {
			if (get_class($node) == 'DOMCdataSection') {
				$embed_prefix = "\n<!--{$comment_start}--><![CDATA[{$comment_start} ><!--{$comment_end}\n";
				$embed_suffix = "\n{$comment_start}--><!]]>{$comment_end}\n";
				// Splits a nested CDATA end marker, as libxml2 does.
				$data = str_replace(']]>', ']]]]><![CDATA[>', $node->data);
				$fragment = $dom_document->createDocumentFragment();
				$fragment->appendXML($embed_prefix . $data . $embed_suffix);
				$dom_element->appendChild($fragment);
				$dom_element->removeChild($node);
			}
		}
	}
}

if (!function_exists('_anachron_d7_graph_depth_first_search')) {
	/**
	 * Orders the vertices of a dependency graph, as Drupal 7's drupal_depth_first_search() did.
	 *
	 * @param array $graph
	 *   The graph, with 'edges' per vertex. Paths, components and weights are set in place.
	 */
	function _anachron_d7_graph_depth_first_search(&$graph)
	{
		$state = [
			'last_visit_order' => [],
			'components' => [],
		];
		foreach ($graph as $start => $data) {
			_anachron_d7_graph_visit($graph, $state, $start);
		}

		$component_weights = [];
		foreach ($state['last_visit_order'] as $vertex) {
			$component = $graph[$vertex]['component'];
			if (!isset($component_weights[$component])) {
				$component_weights[$component] = 0;
			}
			$graph[$vertex]['weight'] = $component_weights[$component]--;
		}
	}
}

if (!function_exists('_anachron_d7_graph_visit')) {
	/**
	 * Visits one vertex of a dependency graph, as Drupal 7's _drupal_depth_first_search() did.
	 *
	 * @param array $graph
	 *   The graph.
	 * @param array $state
	 *   The search state: last visit order and components.
	 * @param string $start
	 *   The vertex.
	 * @param string|null $component
	 *   The component of the caller.
	 */
	function _anachron_d7_graph_visit(&$graph, &$state, $start, &$component = null)
	{
		if (!isset($component)) {
			$component = $start;
		}
		if (isset($graph[$start]['paths'])) {
			return;
		}
		$graph[$start]['paths'] = [];
		$graph[$start]['component'] = $component;
		$state['components'][$component][] = $start;

		if (isset($graph[$start]['edges'])) {
			foreach ($graph[$start]['edges'] as $end => $v) {
				$graph[$start]['paths'][$end] = $v;

				if (isset($graph[$end]['component']) && $component != $graph[$end]['component']) {
					// Merge into the component that already holds the vertex.
					$new_component = $graph[$end]['component'];
					foreach ($state['components'][$component] as $vertex) {
						$graph[$vertex]['component'] = $new_component;
						$state['components'][$new_component][] = $vertex;
					}
					unset($state['components'][$component]);
					$component = $new_component;
				}
				if (isset($graph[$end])) {
					_anachron_d7_graph_visit($graph, $state, $end, $component);
					$graph[$start]['paths'] += $graph[$end]['paths'];
				}
			}
		}

		foreach ($graph[$start]['paths'] as $end => $v) {
			if (isset($graph[$end])) {
				$graph[$end]['reverse_paths'][$start] = $v;
			}
		}
		$state['last_visit_order'][] = $start;
	}
}

if (!function_exists('_anachron_d7_shortcut_set_object')) {
	/**
	 * Builds a Drupal 7 shortcut set object from a Drupal 11 shortcut set.
	 *
	 * The links are the set's shortcut entities, as rows shaped like menu_load_links() rows.
	 *
	 * @param \Drupal\shortcut\ShortcutSetInterface $set
	 *   The shortcut set.
	 *
	 * @return object
	 *   The object with 'set_name', 'title' and 'links'.
	 */
	function _anachron_d7_shortcut_set_object($set)
	{
		$links = [];
		$shortcuts = \Drupal::entityTypeManager()
			->getStorage('shortcut')
			->loadByProperties(['shortcut_set' => $set->id()]);
		foreach ($shortcuts as $shortcut) {
			$uri = (string) $shortcut->get('link')->uri;
			$links[] = [
				'mlid' => (int) $shortcut->id(),
				'menu_name' => $set->id(),
				'link_path' => str_starts_with($uri, 'internal:')
					? ltrim(substr($uri, 9), '/')
					: $uri,
				'link_title' => (string) $shortcut->label(),
				'weight' => (int) $shortcut->get('weight')->value,
				'options' => [],
			];
		}
		usort($links, static fn($a, $b): int => $a['weight'] <=> $b['weight']);
		return (object) [
			'set_name' => $set->id(),
			'title' => (string) $set->label(),
			'links' => $links,
		];
	}
}

/**
 * Says whether the caller of the calling function sits in a Drupal 7 module.
 *
 * Such a module has an `.info` file beside the calling file or up to two directories above.
 */
function anachron_d7_caller(): bool
{
	$directory = dirname(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['file'] ?? '');
	for ($level = 0; $level < 3; $level++, $directory = dirname($directory)) {
		if (glob("$directory/*.info") !== []) {
			return true;
		}
	}
	return false;
}

<?php

declare(strict_types=1);

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\Entity\BaseFieldOverride;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeTypeInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;

function node_load_multiple(array $nids = [], array $conditions = [], bool $reset = false)
{
	return entity_load('node', $nids, $conditions, $reset);
}

function node_load(int|string|null $nid = null, int|string|null $vid = null, bool $reset = false)
{
	// an empty id list in entity_load() loads every node
	if ($nid === null && $vid === null) {
		return false;
	}
	$nids = isset($nid) ? [$nid] : [];
	$conditions = isset($vid) ? ['vid' => $vid] : [];
	$node = node_load_multiple($nids, $conditions, $reset);
	return $node ? reset($node) : false;
}

function node_view($node, $view_mode = 'full', $langcode = null)
{
	$node = LegacyEntity::unwrap($node);
	return \Drupal::entityTypeManager()->getViewBuilder('node')->view($node, $view_mode, $langcode);
}

function node_type_get_name(EntityInterface|LegacyEntity|string $node): string|false
{
	$node = LegacyEntity::unwrap($node);
	if ($node instanceof EntityInterface) {
		return $node->bundle();
	}

	$type = NodeType::load($node);
	return $type !== null ? (string) $type->label() : false;
}

function node_type_load(string $name): ?NodeTypeInterface
{
	return NodeType::load($name);
}

/**
 * @param array{
 *   type?: string,
 *   name?: string,
 *   base?: string,
 *   description?: string,
 *   help?: string,
 *   custom?: int,
 *   modified?: int,
 *   locked?: int,
 *   disabled?: int,
 *   is_new?: int,
 *   has_title?: int,
 *   title_label?: string
 * } $info
 */
function node_type_set_defaults(array $info = []): NodeTypeInterface
{
	return NodeType::create($info);
}

function node_type_save(NodeTypeInterface $info): int
{
	return $info->save();
}

function node_type_delete(string $type): void
{
	$nodeType = NodeType::load($type);
	$nodeType?->delete();
}

/**
 * Adds the body field to a node type, as Drupal 11's deprecated node_add_body_field() did.
 *
 * Drupal 11 removes that function in 12 with no replacement, so its field and display setup is
 * repeated here.
 */
function node_types_add_body_field(NodeTypeInterface $type, string $label): void
{
	if (FieldConfig::loadByName('node', $type->id(), 'body') !== null) {
		return;
	}
	anachron_require_text_with_summary();
	FieldConfig::create([
		'field_storage' => FieldStorageConfig::loadByName('node', 'body'),
		'bundle' => $type->id(),
		'label' => $label,
		'settings' => ['display_summary' => true, 'allowed_formats' => []],
	])->save();

	$displays = \Drupal::service('entity_display.repository');
	$displays
		->getFormDisplay('node', $type->id())
		->setComponent('body', ['type' => 'text_textarea_with_summary'])
		->save();
	$displays
		->getViewDisplay('node', $type->id())
		->setComponent('body', ['label' => 'hidden', 'type' => 'text_default'])
		->save();
	if (isset($displays->getViewModes('node')['teaser'])) {
		$displays
			->getViewDisplay('node', $type->id(), 'teaser')
			->setComponent('body', ['label' => 'hidden', 'type' => 'text_summary_or_trimmed'])
			->save();
	}
}

/**
 * Creates the node types that enabled modules declare in `hook_node_info()`.
 *
 * Drupal 7 kept the declared types in a table and added the missing ones here. Drupal 11 has no
 * such hook, so a type is created as a config entity when none of that name exists. `has_body`
 * adds a body field and `title_label` overrides the title label. `has_title` and `locked` are
 * recorded and not applied.
 */
function node_types_rebuild(): void
{
	$handler = \Drupal::moduleHandler();
	$declared = [];
	$handler->invokeAllWith('node_info', function (callable $hook, string $module) use (
		&$declared,
	) {
		foreach ($hook() ?: [] as $type => $info) {
			$declared[$type] = ['module' => $module] + (array) $info;
		}
	});
	$handler->alter('node_info', $declared);

	foreach ($declared as $type => $info) {
		$type = (string) $type;
		if (!isset($info['name']) || NodeType::load($type) !== null) {
			continue;
		}
		$nodeType = NodeType::create([
			'type' => $type,
			'name' => $info['name'],
			'description' => $info['description'] ?? '',
			'help' => $info['help'] ?? '',
			'new_revision' => true,
		]);
		$nodeType->save();
		if (!empty($info['has_body'])) {
			node_types_add_body_field($nodeType, (string) ($info['body_label'] ?? 'Body'));
		}
		if (isset($info['title_label']) && $info['title_label'] !== 'Title') {
			BaseFieldOverride::create([
				'field_name' => 'title',
				'entity_type' => 'node',
				'bundle' => $type,
				'label' => (string) $info['title_label'],
			])->save();
		}
		$dropped = array_keys(
			array_filter(
				array_intersect_key($info, array_flip(['has_title', 'locked'])),
				static fn($value, $key) => $key === 'locked'
					? (bool) $value
					: $value !== 'Title' && $value !== 1,
				ARRAY_FILTER_USE_BOTH,
			),
		);
		CompatibilityRecord::note(
			'node_types_rebuild',
			$dropped === [] ? CompatibilityRecord::PRESERVED : CompatibilityRecord::CHANGED,
			"created node type $type for {$info['module']}" .
				($dropped === [] ? '' : '; not applied: ' . implode(', ', $dropped)),
		);
	}
}

/**
 * Lists the content types with configured permissions, as Drupal 7 did: every type here.
 *
 * @return string[]
 */
function node_permissions_get_configured_types(): array
{
	return array_keys(NodeType::loadMultiple());
}

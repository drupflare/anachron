<?php

declare(strict_types=1);

use Drupal\Core\Entity\EntityInterface;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeTypeInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;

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
	return \Drupal::entityTypeManager()->getViewBuilder('node')->view($node, $view_mode, $langcode);
}

function node_type_get_name(EntityInterface|string $node): string|false
{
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
 * Creates the node types that enabled modules declare in `hook_node_info()`.
 *
 * Drupal 7 kept the declared types in a table and added the missing ones here. Drupal 11 has no
 * such hook, so a type is created as a config entity when none of that name exists. Keys with no
 * counterpart (`has_title`, `title_label`, `has_body`, `locked`) are recorded and not applied.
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
		NodeType::create([
			'type' => $type,
			'name' => $info['name'],
			'description' => $info['description'] ?? '',
			'help' => $info['help'] ?? '',
			'new_revision' => true,
		])->save();
		$dropped = array_keys(
			array_filter(
				array_intersect_key(
					$info,
					array_flip(['has_title', 'title_label', 'has_body', 'locked']),
				),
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

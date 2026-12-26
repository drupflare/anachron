<?php

/**
 * @file
 * Drupal 7 functions from modules/node.
 */

declare(strict_types=1);

use Drupal\Component\Utility\SortArray;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Url;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;
use Drupflare\Anachron\Drupal\Entity\WrappedConfigEntity;

if (!function_exists('node_type_get_types')) {
	/**
	 * Lists the node types keyed by machine name, as Drupal 7's node_type_get_types() did.
	 *
	 * Each type is a WrappedConfigEntity, so Drupal 7 property reads such as `$type->name` keep
	 * working.
	 *
	 * @return array<string, WrappedConfigEntity>
	 *   The types keyed by machine name.
	 */
	function node_type_get_types(): array
	{
		return array_map(
			static fn(ConfigEntityInterface $type) => new WrappedConfigEntity($type),
			NodeType::loadMultiple(),
		);
	}
}

if (!function_exists('node_type_get_type')) {
	/**
	 * Returns one node type, as Drupal 7's node_type_get_type() did.
	 *
	 * @param \Drupal\Core\Entity\EntityInterface|string $node
	 *   A node, or a node type machine name.
	 *
	 * @return \Drupflare\Anachron\Drupal\Entity\WrappedConfigEntity|false
	 *   The type, or false when no type has that name.
	 */
	function node_type_get_type(
		EntityInterface|LegacyEntity|string $node,
	): WrappedConfigEntity|false {
		$node = LegacyEntity::unwrap($node);
		$type = $node instanceof EntityInterface ? $node->bundle() : $node;
		$node_type = NodeType::load($type);
		return $node_type === null ? false : new WrappedConfigEntity($node_type);
	}
}

if (!function_exists('node_delete_multiple')) {
	/**
	 * Deletes nodes by ID, as Drupal 7's node_delete_multiple() did.
	 *
	 * An empty list deletes nothing. Drupal 7 treated an empty list the same way.
	 *
	 * @param array<int|string> $nids
	 *   The node IDs.
	 */
	function node_delete_multiple(array $nids): void
	{
		if ($nids === []) {
			return;
		}
		$storage = \Drupal::entityTypeManager()->getStorage('node');
		$storage->delete($storage->loadMultiple($nids));
	}
}

if (!function_exists('node_delete')) {
	/**
	 * Deletes one node, as Drupal 7's node_delete() did.
	 *
	 * @param int|string $nid
	 *   The node ID.
	 */
	function node_delete($nid): void
	{
		node_delete_multiple([$nid]);
	}
}

if (!function_exists('node_save')) {
	/**
	 * Saves a node from a Drupal 7 node object, as Drupal 7's node_save() did.
	 *
	 * An object with no nid, or with is_new set, is inserted. Other objects update the node with
	 * that nid, and an nid with no node is inserted as a new one. Properties that name fields are
	 * copied onto them, and a revision is made when $node->revision is set.
	 *
	 * @param object $node
	 *   The node object.
	 *
	 * @return int
	 *   SAVED_NEW (1) or SAVED_UPDATED (2).
	 */
	function node_save(object $node): int
	{
		// a view's edits are on its entity already
		if ($node instanceof LegacyEntity) {
			return $node->save();
		}
		$is_new = $node->is_new ?? empty($node->nid);
		$storage = \Drupal::entityTypeManager()->getStorage('node');
		$entity = $is_new || empty($node->nid) ? null : $storage->load($node->nid);
		if ($entity === null) {
			$entity = Node::create(['type' => $node->type]);
		}
		$now = anachron_request_time();
		if (empty($node->created)) {
			$node->created = $now;
		}
		$node->changed = $now;
		$node->timestamp = $now;
		anachron_d7_set_fields($entity, get_object_vars($node), [
			'nid',
			'vid',
			'type',
			'is_new',
			'original',
			'old_vid',
			'revision',
			'log',
			'timestamp',
			'language',
		]);
		$entity->setNewRevision(!empty($node->revision));
		if (!empty($node->log)) {
			$entity->setRevisionLogMessage($node->log);
		}
		$new = $entity->isNew();
		$entity->save();
		$node->nid = $entity->id();
		$node->vid = $entity->getRevisionId();
		$node->is_new = false;
		return $new ? SAVED_NEW : SAVED_UPDATED;
	}
}

if (!function_exists('node_object_prepare')) {
	/**
	 * Fills the defaults of a node object before its form is shown, as Drupal 7 did.
	 *
	 * Defaults come from the node_options_TYPE variable. A new node takes the current user as its
	 * author and the request time as its creation time. The type's prepare hook and the
	 * node_prepare hooks then run.
	 *
	 * @param object $node
	 *   The node object, changed in place.
	 */
	function node_object_prepare(object $node): void
	{
		$node_options = variable_get('node_options_' . $node->type, ['status', 'promote']);
		if (!isset($node->nid) || isset($node->is_new)) {
			foreach (['status', 'promote', 'sticky'] as $key) {
				if (!isset($node->{$key})) {
					$node->{$key} = (int) in_array($key, $node_options, true);
				}
			}
			$node->uid = (int) \Drupal::currentUser()->id();
			$node->created = anachron_request_time();
		} else {
			$node->date = format_date($node->created, 'custom', 'Y-m-d H:i:s O');
			$node->log = null;
		}
		$node->revision = in_array('revision', $node_options, true);
		$base = anachron_d7_node_base($node->type);
		if (module_hook($base, 'prepare')) {
			$function = $base . '_prepare';
			$function($node);
		}
		module_invoke_all('node_prepare', $node);
	}
}

if (!function_exists('node_hook')) {
	/**
	 * Says whether a node type's base module implements a hook, as Drupal 7's node_hook() did.
	 *
	 * The base module is the type's anachron base setting, and 'node' when the type has none.
	 *
	 * @param object|string $node
	 *   The node, with a type property, or the type's machine name.
	 * @param string $hook
	 *   The hook name, without the module prefix.
	 */
	function node_hook($node, $hook): bool
	{
		return module_hook(
			anachron_d7_node_base(is_object($node) ? $node->type : (string) $node),
			$hook,
		);
	}
}

if (!function_exists('_node_revision_access')) {
	/**
	 * Checks access to a node revision, as Drupal 7's _node_revision_access() did.
	 *
	 * The current revision cannot be reverted to or deleted, and a node with one revision has none
	 * to show. Access is cached per revision, user and operation.
	 */
	function _node_revision_access($node, $op = 'view', $account = null): bool
	{
		static $access = [];
		$map = [
			'view' => 'view revisions',
			'update' => 'revert revisions',
			'delete' => 'delete revisions',
		];
		$entity = anachron_d7_entity_of($node);
		if (!($entity instanceof NodeInterface) || !isset($map[$op])) {
			return false;
		}
		$account ??= \Drupal::currentUser();
		$cid = $entity->getRevisionId() . ':' . $account->id() . ':' . $op;
		if (!isset($access[$cid])) {
			if (!user_access($map[$op], $account) && !user_access('administer nodes', $account)) {
				return $access[$cid] = false;
			}
			$storage = \Drupal::entityTypeManager()->getStorage('node');
			$current = $storage->load($entity->id());
			if (!($current instanceof NodeInterface)) {
				return $access[$cid] = false;
			}
			$is_current = $current->getRevisionId() === $entity->getRevisionId();
			$revisions = count($storage->revisionIds($entity));
			if ($is_current && ($revisions === 1 || $op === 'update' || $op === 'delete')) {
				$access[$cid] = false;
			} elseif (user_access('administer nodes', $account)) {
				$access[$cid] = true;
			} else {
				$access[$cid] =
					node_access($op, $current, $account) &&
					($is_current || node_access($op, $entity, $account));
			}
		}
		return $access[$cid];
	}
}

if (!function_exists('_node_add_access')) {
	/**
	 * Tells whether the user may add any content, as Drupal 7's _node_add_access() did.
	 *
	 * Drupal 11 gives every node type a form, so only the create permission is checked per type.
	 */
	function _node_add_access(): bool
	{
		foreach (array_keys(node_type_get_types()) as $machine) {
			if (node_access('create', $machine)) {
				return true;
			}
		}
		return user_access('administer content types');
	}
}

if (!function_exists('node_tag_new')) {
	/**
	 * Records the time the current user last viewed a node, as Drupal 7's node_tag_new() did.
	 *
	 * Without the history module there is no table to write, so the refusal is recorded.
	 */
	function node_tag_new($node)
	{
		$uid = (int) \Drupal::currentUser()->id();
		if ($uid === 0) {
			return;
		}
		if (!\Drupal::moduleHandler()->moduleExists('history')) {
			anachron_d7_refuse_call(
				'node_tag_new',
				'the history module is not enabled, so the last view is not stored',
			);
			return;
		}
		db_merge('history')
			->key(['uid' => $uid, 'nid' => anachron_d7_entity_of($node)->id()])
			->fields(['timestamp' => anachron_request_time()])
			->execute();
	}
}

if (!function_exists('node_invoke')) {
	/**
	 * Calls a node type's implementation of a hook, as Drupal 7's node_invoke() did.
	 *
	 * @return mixed
	 *   The hook's return value, or null when the node type does not implement it.
	 */
	function node_invoke($node, $hook, $a2 = null, $a3 = null, $a4 = null)
	{
		$base = anachron_d7_node_base(anachron_d7_entity_of($node)->bundle());
		if (!module_hook($base, $hook)) {
			return null;
		}
		$function = $base . '_' . $hook;
		return $function($node, $a2, $a3, $a4);
	}
}

if (!function_exists('node_view_multiple')) {
	/**
	 * Builds the render array of several nodes, as Drupal 7's node_view_multiple() did.
	 *
	 * The nodes keep the order they were given in, and the list is marked as sorted.
	 *
	 * @return array<string, mixed>
	 *   The build, with the nodes keyed by ID.
	 */
	function node_view_multiple($nodes, $view_mode = 'teaser', $weight = 0, $langcode = null)
	{
		$build = ['nodes' => []];
		$entities_by_view_mode = entity_view_mode_prepare('node', $nodes, $view_mode, $langcode);
		foreach ($entities_by_view_mode as $entity_view_mode => $entities) {
			field_attach_prepare_view('node', $entities, $entity_view_mode, $langcode);
			entity_prepare_view('node', $entities, $langcode);
			foreach ($entities as $entity) {
				$build['nodes'][anachron_d7_entity_of($entity)->id()] = node_view(
					$entity,
					$entity_view_mode,
					$langcode,
				);
			}
		}
		foreach ($nodes as $node) {
			$id = anachron_d7_entity_of($node)->id();
			$build['nodes'][$id]['#weight'] = $weight;
			$weight++;
		}
		uasort($build['nodes'], [SortArray::class, 'sortByWeightElement']);
		$build['nodes']['#sorted'] = true;
		return $build;
	}
}

if (!function_exists('node_page_view')) {
	/**
	 * Builds the page for one node, as Drupal 7's node_page_view() did.
	 *
	 * Sets the title and the canonical and shortlink head links, then returns the full view. Drupal 7
	 * called node_show() for the view, which is not ported; the full view is built directly.
	 */
	function node_page_view($node)
	{
		$entity = anachron_d7_entity_of($node);
		drupal_set_title($entity->label());
		$canonical = $entity->toUrl('canonical', ['absolute' => true])->toString();
		drupal_add_html_head_link(['rel' => 'canonical', 'href' => $canonical], true);
		$shortlink = Url::fromRoute(
			'entity.node.canonical',
			['node' => $entity->id()],
			['absolute' => true],
		)->toString();
		drupal_add_html_head_link(['rel' => 'shortlink', 'href' => $shortlink], true);
		return node_view($entity, 'full');
	}
}

if (!function_exists('node_build_content')) {
	/**
	 * Builds a node's render array, as Drupal 7's node_build_content() did.
	 *
	 * Drupal 7 stored the array on $node->content. A wrapped node cannot take that property: its
	 * __set() writes a field, and a field named content does not exist. The array is returned and the
	 * storing step is recorded as refused. A value that is not a node entity builds nothing.
	 */
	function node_build_content($node, $view_mode = 'full', $langcode = null)
	{
		$entity = anachron_d7_entity_of($node);
		if (!($entity instanceof NodeInterface)) {
			anachron_d7_refuse_call(
				'node_build_content',
				'the value is not a node entity, so no content is built',
			);
			return [];
		}
		anachron_d7_refuse_call(
			'node_build_content',
			'the render array is returned; $node->content is not set on a wrapped node',
		);
		return \Drupal::entityTypeManager()
			->getViewBuilder('node')
			->view($entity, $view_mode, $langcode);
	}
}

if (!function_exists('node_content_form')) {
	/**
	 * Returns the form a node type gets from its base module, as Drupal 7's node_content_form() did.
	 *
	 * The title field is always present, because Drupal 11 node types always have a title.
	 */
	function node_content_form($node, $form_state)
	{
		$form = [];
		$form['title'] = [
			'#type' => 'textfield',
			'#title' => check_plain(
				(string) NodeType::load(anachron_d7_entity_of($node)->bundle())?->get(
					'title_label',
				),
			),
			'#required' => true,
			'#default_value' => anachron_d7_entity_of($node)->label(),
			'#maxlength' => 255,
			'#weight' => -5,
		];
		return $form;
	}
}

if (!function_exists('node_form_submit')) {
	/**
	 * Saves a node from a node form, as Drupal 7's node_form_submit() did.
	 *
	 * The node in the form state gets the submitted values, is saved, and the form is pointed at the
	 * node's page, or at the front page when the user may not view it. The cache clear Drupal 7 ran
	 * is not repeated: saving the entity invalidates its cache tags.
	 */
	function node_form_submit($form, &$form_state)
	{
		$node = $form_state['node'] ?? null;
		$entity = anachron_d7_entity_of($node);
		if (!($entity instanceof NodeInterface)) {
			return;
		}
		entity_form_submit_build_entity('node', $node, $form, $form_state);
		$insert = $entity->isNew();
		node_save($node);
		$args = [
			'@type' => NodeType::load($entity->bundle())?->label(),
			'%title' => $entity->label(),
		];
		drupal_set_message(
			$insert
				? t('@type %title has been created.', $args)
				: t('@type %title has been updated.', $args),
		);
		$form_state['values']['nid'] = $entity->id();
		$form_state['nid'] = $entity->id();
		$form_state['redirect'] = node_access('view', $node) ? 'node/' . $entity->id() : '<front>';
	}
}

if (!function_exists('node_form_submit_build_node')) {
	/**
	 * Builds the node from a node form, as Drupal 7's node_form_submit_build_node() did.
	 *
	 * The form-level submit handlers run first, then the values are copied onto the node with
	 * entity_form_submit_build_entity(). Drupal 7 also ran node_submit() on the node, which sets the
	 * author from a user name and the created time from a date. That function is not ported, so
	 * those two values are not set here.
	 *
	 * Drupal 7 cleared the button's submit handlers before it ran the form-level ones. The port's
	 * form state cannot unset them, so the form-level handlers run directly.
	 *
	 * @param array $form
	 *   The form.
	 * @param array $form_state
	 *   The form state, with the node under 'node'.
	 *
	 * @return object
	 *   The node.
	 */
	function node_form_submit_build_node($form, &$form_state)
	{
		foreach ($form['#submit'] ?? [] as $function) {
			$function($form, $form_state);
		}
		$node = $form_state['node'];
		entity_form_submit_build_entity('node', $node, $form, $form_state);
		foreach (module_implements('node_submit') as $module) {
			$function = $module . '_node_submit';
			$function($node, $form, $form_state);
		}
		return $node;
	}
}

if (!function_exists('node_revision_delete')) {
	/**
	 * Deletes a node revision that is not the current one, as Drupal 7's node_revision_delete() did.
	 *
	 * @return bool
	 *   True when the revision was deleted.
	 */
	function node_revision_delete($revision_id)
	{
		$storage = \Drupal::entityTypeManager()->getStorage('node');
		$revision = $storage->loadRevision($revision_id);
		if ($revision === null) {
			return false;
		}
		$current = $storage->load($revision->id());
		if ((int) $current->getRevisionId() === (int) $revision_id) {
			return false;
		}
		$storage->deleteRevision($revision_id);
		module_invoke_all('node_revision_delete', $revision);
		return true;
	}
}

if (!function_exists('node_action_info')) {
	/**
	 * Lists the node actions, as Drupal 7's node_action_info() did.
	 *
	 * The actions that need a configuration form are left out, because their forms are not here.
	 *
	 * @return array<string, array<string, mixed>>
	 *   Keyed by callback name.
	 */
	function node_action_info(): array
	{
		$labels = [
			'node_publish_action' => t('Publish content'),
			'node_unpublish_action' => t('Unpublish content'),
			'node_make_sticky_action' => t('Make content sticky'),
			'node_make_unsticky_action' => t('Make content unsticky'),
			'node_promote_action' => t('Promote content to front page'),
			'node_unpromote_action' => t('Remove content from front page'),
		];
		return array_map(
			static fn($label): array => [
				'type' => 'node',
				'label' => $label,
				'configurable' => false,
				'behavior' => ['changes_property'],
				'triggers' => [
					'node_presave',
					'comment_insert',
					'comment_update',
					'comment_delete',
				],
			],
			$labels,
		);
	}

	/**
	 * Publishes a node, as Drupal 7's node_publish_action() did.
	 *
	 * @param object $node
	 *   The node, changed in place.
	 * @param array<string, mixed> $context
	 *   Not read.
	 */
	function node_publish_action(object $node, array $context = []): void
	{
		$node->status = 1;
	}

	/**
	 * Unpublishes a node, as Drupal 7's node_unpublish_action() did.
	 *
	 * @param object $node
	 *   The node, changed in place.
	 * @param array<string, mixed> $context
	 *   Not read.
	 */
	function node_unpublish_action(object $node, array $context = []): void
	{
		$node->status = 0;
	}

	/**
	 * Makes sticky a node, as Drupal 7's node_make_sticky_action() did.
	 *
	 * @param object $node
	 *   The node, changed in place.
	 * @param array<string, mixed> $context
	 *   Not read.
	 */
	function node_make_sticky_action(object $node, array $context = []): void
	{
		$node->sticky = 1;
	}

	/**
	 * Makes unsticky a node, as Drupal 7's node_make_unsticky_action() did.
	 *
	 * @param object $node
	 *   The node, changed in place.
	 * @param array<string, mixed> $context
	 *   Not read.
	 */
	function node_make_unsticky_action(object $node, array $context = []): void
	{
		$node->sticky = 0;
	}

	/**
	 * Promotes a node, as Drupal 7's node_promote_action() did.
	 *
	 * @param object $node
	 *   The node, changed in place.
	 * @param array<string, mixed> $context
	 *   Not read.
	 */
	function node_promote_action(object $node, array $context = []): void
	{
		$node->promote = 1;
	}

	/**
	 * Demotes a node, as Drupal 7's node_unpromote_action() did.
	 *
	 * @param object $node
	 *   The node, changed in place.
	 * @param array<string, mixed> $context
	 *   Not read.
	 */
	function node_unpromote_action(object $node, array $context = []): void
	{
		$node->promote = 0;
	}
}

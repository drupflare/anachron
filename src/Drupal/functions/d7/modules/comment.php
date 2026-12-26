<?php

/**
 * @file
 * Drupal 7 functions from modules/comment.
 */

declare(strict_types=1);

use Drupal\Component\Utility\SortArray;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\comment\CommentInterface;
use Drupal\user\EntityOwnerInterface;
use Drupflare\Anachron\Drupal\Entity\LegacyEntity;

if (!function_exists('comment_save')) {
	/**
	 * Saves a comment from a Drupal 7 comment object, as Drupal 7's comment_save() did.
	 *
	 * A comment with no cid is inserted on the node named by nid, in the `comment` field with the
	 * `comment` comment type. Its body comes from the comment property, and its status defaults to
	 * published only for users with the skip comment approval permission.
	 *
	 * @param object $comment
	 *   The comment object.
	 *
	 * @return int
	 *   SAVED_NEW (1) or SAVED_UPDATED (2).
	 */
	function comment_save(object $comment): int
	{
		if ($comment instanceof LegacyEntity) {
			return $comment->save();
		}
		$defaults = [
			'mail' => '',
			'homepage' => '',
			'name' => '',
			'status' => user_access('skip comment approval')
				? COMMENT_PUBLISHED
				: COMMENT_NOT_PUBLISHED,
		];
		foreach ($defaults as $key => $default) {
			if (!isset($comment->{$key})) {
				$comment->{$key} = $default;
			}
		}
		if (!isset($comment->node_type)) {
			$node = \Drupal::entityTypeManager()->getStorage('node')->load($comment->nid);
			$comment->node_type = 'comment_node_' . $node?->bundle();
		}
		$storage = \Drupal::entityTypeManager()->getStorage('comment');
		$entity = empty($comment->cid) ? null : $storage->load($comment->cid);
		if ($entity === null) {
			$entity = \Drupal::entityTypeManager()
				->getStorage('comment')
				->create([
					'entity_type' => 'node',
					'entity_id' => $comment->nid,
					'field_name' => 'comment',
					'comment_type' => 'comment',
				]);
		}
		anachron_d7_set_fields($entity, get_object_vars($comment), [
			'cid',
			'nid',
			'node_type',
			'language',
			'comment',
			'format',
			'original',
			'is_new',
		]);
		$entity->set('comment_body', [
			'value' => (string) ($comment->comment ?? ''),
			'format' => $comment->format ?? null,
		]);
		$new = $entity->isNew();
		$entity->save();
		$comment->cid = $entity->id();
		return $new ? SAVED_NEW : SAVED_UPDATED;
	}
}

if (!function_exists('comment_load_multiple')) {
	/**
	 * Loads comments by ID and conditions, as Drupal 7's comment_load_multiple() did.
	 *
	 * @param array<int|string> $cids
	 *   The comment IDs.
	 * @param array<string, mixed> $conditions
	 *   Property conditions.
	 * @param bool $reset
	 *   Forgets the cached copies first.
	 *
	 * @return array<int|string, EntityInterface>
	 *   The comments keyed by ID.
	 */
	function comment_load_multiple(
		array $cids = [],
		array $conditions = [],
		bool $reset = false,
	): array {
		return anachron_d7_load_entities('comment', $cids, $conditions, $reset);
	}
}

if (!function_exists('comment_view_multiple')) {
	/**
	 * Builds the render arrays for comments, as Drupal 7's comment_view_multiple() did.
	 *
	 * The node is not read. A Drupal 11 comment knows the entity it belongs to. Each comment gets
	 * `#weight` counting up from $weight, in the order given.
	 *
	 * @param array<int|string, \Drupal\Core\Entity\EntityInterface> $comments
	 *   The comments.
	 * @param mixed $node
	 *   Unused.
	 * @param string $view_mode
	 *   The view mode.
	 * @param int $weight
	 *   The weight of the first comment.
	 * @param string|null $langcode
	 *   The language to show, or null for the current one.
	 *
	 * @return array<int|string, array<string, mixed>|bool>
	 *   The render arrays keyed by comment ID, sorted by weight, and `#sorted` set to true.
	 */
	function comment_view_multiple(
		array $comments,
		$node = null,
		string $view_mode = 'full',
		int $weight = 0,
		?string $langcode = null,
	): array {
		$build = \Drupal::entityTypeManager()
			->getViewBuilder('comment')
			->viewMultiple($comments, $view_mode, $langcode);
		foreach ($comments as $comment) {
			if (isset($build[$comment->id()])) {
				$build[$comment->id()]['#weight'] = $weight;
			}
			$weight++;
		}
		uasort($build, [SortArray::class, 'sortByWeightProperty']);
		$build['#sorted'] = true;
		return $build;
	}
}

if (!function_exists('comment_access')) {
	/**
	 * Says whether the current user may edit a comment, as Drupal 7's comment_access() did.
	 *
	 * Only the edit operation is answered. Any other operation is denied. Drupal 7 answered it
	 * with no value at all.
	 *
	 * @param string $op
	 *   The operation. Only "edit" is granted.
	 * @param mixed $comment
	 *   The comment. Anything that is not a comment entity is denied.
	 * @param \Drupal\Core\Session\AccountInterface|null $account
	 *   The account, or null for the current user.
	 *
	 * @return bool
	 *   True when access is granted.
	 */
	function comment_access(string $op, $comment, ?AccountInterface $account = null): bool
	{
		$comment = LegacyEntity::unwrap($comment);
		if (
			$op !== 'edit' ||
			!($comment instanceof EntityOwnerInterface) ||
			!($comment instanceof EntityPublishedInterface) ||
			$comment->getEntityTypeId() !== 'comment'
		) {
			return false;
		}
		$account ??= \Drupal::currentUser();
		if ($account->hasPermission('administer comments')) {
			return true;
		}
		return $account->isAuthenticated() &&
			(int) $account->id() === (int) $comment->getOwnerId() &&
			$comment->isPublished() &&
			$account->hasPermission('edit own comments');
	}
}

if (!function_exists('_comment_get_modes')) {
	/**
	 * Lists the comment display modes, as Drupal 7's _comment_get_modes() did.
	 */
	function _comment_get_modes()
	{
		return [
			COMMENT_MODE_FLAT => t('Flat list'),
			COMMENT_MODE_THREADED => t('Threaded list'),
		];
	}
}

if (!function_exists('_comment_per_page')) {
	/**
	 * Lists the comments-per-page choices, as Drupal 7's _comment_per_page() did.
	 */
	function _comment_per_page()
	{
		return drupal_map_assoc([10, 30, 50, 70, 90, 150, 200, 250, 300]);
	}
}

if (!function_exists('comment_load')) {
	/**
	 * Loads one comment, as Drupal 7's comment_load() did.
	 *
	 * @return mixed
	 *   The comment, or FALSE when there is none.
	 */
	function comment_load($cid, $reset = false)
	{
		$comments = comment_load_multiple([$cid], [], $reset);
		return $comments ? $comments[$cid] : false;
	}
}

if (!function_exists('comment_get_thread')) {
	/**
	 * Lists the comment IDs of a node in display order, as Drupal 7's comment_get_thread() did.
	 *
	 * Flat mode sorts by comment ID; threaded mode sorts by thread. Unpublished comments are left out
	 * unless the user may administer comments. The list is paged at $comments_per_page through a pager
	 * that the caller renders.
	 *
	 * @return list<int|string>
	 *   The comment IDs.
	 */
	function comment_get_thread($node, $mode, $comments_per_page)
	{
		$entity = anachron_d7_entity_of($node);
		$query = \Drupal::entityQuery('comment')
			->accessCheck(true)
			->condition('entity_type', 'node')
			->condition('entity_id', $entity->id());
		if (!user_access('administer comments')) {
			$query->condition('status', COMMENT_PUBLISHED);
		}
		if ($mode === COMMENT_MODE_FLAT) {
			$query->sort('cid', 'ASC');
		} else {
			$query->sort('thread', 'ASC');
		}
		$query->pager((int) $comments_per_page);
		return array_values($query->execute());
	}
}

if (!function_exists('comment_prepare_thread')) {
	/**
	 * Marks each comment with its depth and the divs to open or close.
	 *
	 * Drupal 7's comment_prepare_thread() did the same.
	 *
	 * The properties are set on the comment objects, so a wrapped comment cannot keep them.
	 *
	 * @param array<int|string, object> $comments
	 *   The comments keyed by ID, changed in place.
	 */
	function comment_prepare_thread(&$comments)
	{
		$first_new = true;
		$divs = 0;
		$key = null;
		foreach ($comments as $key => $comment) {
			// mark_read is 0 in drupal 7 includes/theme.inc
			if ($first_new && $comment->new != 0) {
				$first_new = false;
				$comment->first_new = true;
			}
			$comment->depth = count(explode('.', $comment->thread)) - 1;
			if ($comment->depth > $divs) {
				$comment->divs = 1;
				$divs++;
			} else {
				$comment->divs = $comment->depth - $divs;
				while ($comment->depth < $divs) {
					$divs--;
				}
			}
			$comments[$key] = $comment;
		}
		if ($key !== null) {
			$comments[$key]->divs_final = $divs;
		}
	}
}

if (!function_exists('comment_delete_multiple')) {
	/**
	 * Deletes comments and all of their replies, as Drupal 7's comment_delete_multiple() did.
	 */
	function comment_delete_multiple($cids)
	{
		$storage = \Drupal::entityTypeManager()->getStorage('comment');
		$all = array_values($cids);
		$frontier = $all;
		while ($frontier !== []) {
			$children = array_values(
				\Drupal::entityQuery('comment')
					->accessCheck(false)
					->condition('pid', $frontier, 'IN')
					->execute(),
			);
			$all = array_merge($all, $children);
			$frontier = $children;
		}
		$comments = $storage->loadMultiple(array_unique($all));
		if ($comments !== []) {
			$storage->delete($comments);
		}
	}
}

if (!function_exists('comment_num_new')) {
	/**
	 * Counts the published comments on a node that are newer than the user's last view, as Drupal 7 did.
	 *
	 * With no timestamp, the time of the user's last view comes from the history table. Anonymous users
	 * get FALSE, as in Drupal 7.
	 *
	 * @return int|false
	 *   The count, or false for an anonymous user.
	 */
	function comment_num_new($nid, $timestamp = 0)
	{
		$uid = (int) \Drupal::currentUser()->id();
		if ($uid === 0) {
			return false;
		}
		if (!$timestamp && \Drupal::moduleHandler()->moduleExists('history')) {
			$timestamp = (int) \Drupal::database()
				->select('history', 'h')
				->fields('h', ['timestamp'])
				->condition('uid', $uid)
				->condition('nid', $nid)
				->execute()
				->fetchField();
		}
		$limit = anachron_node_new_limit();
		$timestamp = $timestamp > $limit ? $timestamp : $limit;
		return (int) \Drupal::entityQuery('comment')
			->accessCheck(false)
			->condition('entity_type', 'node')
			->condition('entity_id', $nid)
			->condition('created', $timestamp, '>')
			->condition('status', COMMENT_PUBLISHED)
			->count()
			->execute();
	}
}

if (!function_exists('comment_view')) {
	/**
	 * Builds a comment's render array, as Drupal 7's comment_view() did.
	 *
	 * The comment is rendered by Drupal 11's view builder, which includes its body and links. The
	 * anchor Drupal 7 printed before each comment is kept as the prefix. The indentation divs of threaded
	 * mode are not built.
	 */
	function comment_view($comment, $node, $view_mode = 'full', $langcode = null)
	{
		$entity = anachron_d7_entity_of($comment);
		if (!($entity instanceof CommentInterface)) {
			return [];
		}
		$build = \Drupal::entityTypeManager()
			->getViewBuilder('comment')
			->view($entity, $view_mode, $langcode);
		$build['#prefix'] = '<a id="comment-' . $entity->id() . '"></a>' . "\n";
		return $build;
	}
}

if (!function_exists('comment_build_content')) {
	/**
	 * Builds a comment's content, as Drupal 7's comment_build_content() did.
	 *
	 * The comment is rendered through the Drupal 11 view builder and the array is returned. Drupal 7
	 * set $comment->content; a wrapped comment cannot take that property, which is recorded as a
	 * refusal. A value that is not a comment entity builds nothing.
	 */
	function comment_build_content($comment, $node, $view_mode = 'full', $langcode = null)
	{
		$entity = anachron_d7_entity_of($comment);
		if (!($entity instanceof CommentInterface)) {
			anachron_d7_refuse_call(
				'comment_build_content',
				'the value is not a comment entity, so no content is built',
			);
			return [];
		}
		anachron_d7_refuse_call(
			'comment_build_content',
			'the render array is returned; $comment->content is not set on a wrapped comment',
		);
		return \Drupal::entityTypeManager()
			->getViewBuilder('comment')
			->view($entity, $view_mode, $langcode);
	}
}

if (!function_exists('comment_node_view')) {
	/**
	 * Adds comment links to a node's view, as Drupal 7's hook_node_view() implementation did.
	 *
	 * The links follow Drupal 7: a teaser gets the comment count, the new-comment link and the add link;
	 * other view modes get the add link. Drupal 7 set them on $node->content, which a plain node object
	 * keeps. A wrapped node cannot take the property, so the links are dropped and that is recorded as a
	 * refusal. The rss view mode adds nothing.
	 */
	function comment_node_view($node, $view_mode)
	{
		$entity = anachron_d7_node_entity($node);
		if ($entity === null || $view_mode === 'rss') {
			return;
		}
		$id = $entity->id();
		$field = anachron_d7_comment_fields($entity)[0] ?? null;
		if ($field === null) {
			return;
		}
		$status = (int) $entity->get($field)->first()?->get('status')->getValue();
		if ($status === COMMENT_NODE_HIDDEN) {
			return;
		}
		$statistics = \Drupal::service('comment.statistics')->read([$entity], 'node');
		$count = (int) ($statistics[$id]['comment_count'] ?? 0);
		$can_access = user_access('access comments');
		$can_post = user_access('post comments');
		$links = [];
		if ($view_mode === 'teaser') {
			if ($can_access && $count > 0) {
				$links['comment-comments'] = [
					'title' => format_plural($count, '1 comment', '@count comments'),
					'href' => 'node/' . $id,
					'attributes' => ['title' => t('Jump to the first comment of this posting.')],
					'fragment' => 'comments',
					'html' => true,
				];
				$new = comment_num_new($id);
				if ($new) {
					$links['comment-new-comments'] = [
						'title' => format_plural($new, '1 new comment', '@count new comments'),
						'href' => 'node/' . $id,
						'query' => comment_new_page_count($count, $new, $entity),
						'attributes' => [
							'title' => t('Jump to the first new comment of this posting.'),
						],
						'fragment' => 'new',
						'html' => true,
					];
				}
			}
			if ($status === COMMENT_NODE_OPEN && $can_post) {
				$links['comment-add'] = [
					'title' => t('Add new comment'),
					'href' => 'comment/reply/' . $id,
					'attributes' => ['title' => t('Add a new comment to this page.')],
					'fragment' => 'comment-form',
				];
			}
		} elseif ($view_mode !== 'search_index' && $view_mode !== 'search_result') {
			if ($status === COMMENT_NODE_OPEN && $can_post) {
				$separate = !anachron_d7_comment_setting($entity, $field, 'form_location', true);
				if ($separate || ($count > 0 && $can_access)) {
					$links['comment-add'] = [
						'title' => t('Add new comment'),
						'attributes' => [
							'title' => t(
								'Share your thoughts and opinions related to this posting.',
							),
						],
						'href' => $separate ? 'comment/reply/' . $id : 'node/' . $id,
						'fragment' => 'comment-form',
					];
				}
			}
		}
		if (is_object($node) && anachron_d7_entity_of($node) === null) {
			$node->content['links']['comment'] = [
				'#theme' => 'links__node__comment',
				'#links' => $links,
				'#attributes' => ['class' => ['links', 'inline']],
			];
		} else {
			anachron_d7_refuse_call(
				'comment_node_view',
				'a wrapped node cannot take the comment links; the links are not attached',
			);
		}
	}
}

if (!function_exists('comment_node_page_additions')) {
	/**
	 * Builds the comment section of a node page, as Drupal 7's comment_node_page_additions() did.
	 *
	 * Drupal 11 renders a node's comments in its comment fields, so the comment field render arrays of
	 * the full view are returned, keyed by field name. The comment list and the comment form are the
	 * field's own output; Drupal 7's wrapper theme is not added.
	 */
	function comment_node_page_additions($node)
	{
		$entity = anachron_d7_node_entity($node);
		if ($entity === null) {
			return [];
		}
		$build = \Drupal::entityTypeManager()->getViewBuilder('node')->view($entity, 'full');
		$additions = [];
		foreach (anachron_d7_comment_fields($entity) as $field) {
			if (isset($build[$field])) {
				$additions[$field] = $build[$field];
			}
		}
		return $additions;
	}
}

if (!function_exists('comment_new_page_count')) {
	/**
	 * Returns the page query that opens a node's first new comment, as Drupal 7's comment_new_page_count() did.
	 *
	 * Returns ['page' => N] for the page that holds the first new comment, as Drupal 7 did, or null when
	 * that page is the first one. Flat mode counts back from the new replies. Threaded mode counts the
	 * published comments whose thread sorts before the thread of the first new reply. The mode and the
	 * page size come from the node's comment field.
	 *
	 * @return array{page: int}|null
	 *   The page of the first new comment, or null when it is on the first page.
	 */
	function comment_new_page_count($num_comments, $new_replies, $node)
	{
		$entity = anachron_d7_node_entity($node);
		$field = $entity === null ? null : anachron_d7_comment_fields($entity)[0] ?? null;
		if ($entity === null || $field === null) {
			return null;
		}
		$mode = (int) anachron_d7_comment_setting(
			$entity,
			$field,
			'default_mode',
			COMMENT_MODE_THREADED,
		);
		$per_page = (int) anachron_d7_comment_setting($entity, $field, 'per_page', 50);
		if ($num_comments <= $per_page) {
			return null;
		}
		if ($mode === COMMENT_MODE_FLAT) {
			$pageno = ($num_comments - $new_replies) / $per_page;
		} else {
			$published = static fn($query) => $query
				->condition('entity_type', 'node')
				->condition('entity_id', (int) $entity->id())
				->condition('field_name', $field)
				->condition('status', COMMENT_PUBLISHED);
			$database = \Drupal::database();
			$new_threads = $published(
				$database->select('comment_field_data', 'c')->fields('c', ['thread']),
			)
				->orderBy('created', 'DESC')
				->orderBy('cid', 'DESC')
				->range(0, (int) $new_replies)
				->execute()
				->fetchCol();
			if ($new_threads === []) {
				return null;
			}
			$stripped = array_map(
				static fn(string $thread): string => substr($thread, 0, -1),
				$new_threads,
			);
			sort($stripped, SORT_STRING);
			$first = $stripped[0];
			$count = 0;
			$threads = $published(
				$database->select('comment_field_data', 'c')->fields('c', ['thread']),
			)
				->execute()
				->fetchCol();
			foreach ($threads as $thread) {
				if (strcmp(substr($thread, 0, -1), $first) < 0) {
					$count++;
				}
			}
			$pageno = $count / $per_page;
		}
		return $pageno >= 1 ? ['page' => (int) $pageno] : null;
	}
}

if (!function_exists('comment_reply')) {
	/**
	 * Builds the reply page for a comment, as Drupal 7's comment_reply() did.
	 *
	 * Returns the comment form for a new reply to the node, or to the comment $pid, as Drupal 7's reply
	 * page did. The form is the Drupal 11 comment form. An empty array is returned when the user may not
	 * post, when the node has no comment field, or when the parent comment is not a published comment on
	 * this node. Drupal 7's breadcrumb and parent-comment display are not built.
	 */
	function comment_reply($node, $pid = null)
	{
		$entity = anachron_d7_node_entity($node);
		$field = $entity === null ? null : anachron_d7_comment_fields($entity)[0] ?? null;
		if ($entity === null || $field === null || !user_access('post comments')) {
			return [];
		}
		$storage = \Drupal::entityTypeManager()->getStorage('comment');
		$values = ['entity_type' => 'node', 'entity_id' => $entity->id(), 'field_name' => $field];
		if ($pid) {
			$parent = $storage->load($pid);
			if (
				!($parent instanceof CommentInterface) ||
				!user_access('access comments') ||
				(int) $parent->getCommentedEntityId() !== (int) $entity->id() ||
				!$parent->isPublished()
			) {
				return [];
			}
			$values['pid'] = (int) $pid;
		}
		return [
			'comment_form' => \Drupal::service('entity.form_builder')->getForm(
				$storage->create($values),
			),
		];
	}
}

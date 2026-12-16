<?php

/**
 * @file
 * Drupal 7 functions that Drupal 11 deprecated and Drupal 12 removed.
 *
 * They come from the comment, file, image, node, system and user modules.
 *
 * Each `anachron_<name>()` is always defined, so tests can call it on Drupal 11 too. The Drupal 7
 * name is defined from Drupal 12 on. A function_exists() test cannot decide that, because these
 * functions load before core includes its module files and the test is always false, so the
 * version decides; on Drupal 11 the name stays core's own deprecated function.
 */

declare(strict_types=1);

use Drupal\comment\CommentInterface;
use Drupal\file\FileInterface;
use Drupal\node\NodeAccessControlHandlerInterface;

/**
 * Tells whether the running core is Drupal 12 or later.
 */
function anachron_core_is_twelve(): bool
{
	return version_compare(\Drupal::VERSION, '12.0.0', '>=');
}

/**
 * Returns the path and anchor of a comment, as Drupal 7's comment_uri() did.
 */
function anachron_comment_uri(CommentInterface $comment): array
{
	return [
		'path' => 'comment/' . $comment->id(),
		'options' => ['fragment' => 'comment-' . $comment->id()],
	];
}

if (!function_exists('comment_uri') && anachron_core_is_twelve()) {
	/**
	 * Returns the path and anchor of a comment, as Drupal 7's comment_uri() did.
	 */
	function comment_uri(CommentInterface $comment): array
	{
		return anachron_comment_uri($comment);
	}
}

/**
 * Returns the download headers of a file, as Drupal 7's file_get_content_headers() did.
 */
function anachron_file_get_content_headers(FileInterface $file): array
{
	return [
		'Content-Type' => mime_header_encode($file->getMimeType()),
		'Content-Length' => $file->getSize(),
		'Cache-Control' => 'private',
	];
}

if (!function_exists('file_get_content_headers') && anachron_core_is_twelve()) {
	/**
	 * Returns the download headers of a file, as Drupal 7's file_get_content_headers() did.
	 */
	function file_get_content_headers(FileInterface $file): array
	{
		return anachron_file_get_content_headers($file);
	}
}

/**
 * Turns an anchor keyword into a pixel offset, as Drupal 7's image_filter_keyword() did.
 *
 * Core's Image::getKeywordOffset() throws on a number, which Drupal 7 passed through unchanged.
 */
function anachron_image_filter_keyword($value, $current_pixels, $new_pixels)
{
	return _image_d7_filter_keyword($value, $current_pixels, $new_pixels);
}

if (!function_exists('image_filter_keyword') && anachron_core_is_twelve()) {
	/**
	 * Turns an anchor keyword into a pixel offset, as Drupal 7's image_filter_keyword() did.
	 */
	function image_filter_keyword($value, $current_pixels, $new_pixels)
	{
		return anachron_image_filter_keyword($value, $current_pixels, $new_pixels);
	}
}

/**
 * Renders a titled list of node links, as Drupal 7's node_title_list() did.
 */
function anachron_node_title_list($result, $title = null): array|false
{
	$items = [];
	foreach ($result as $node) {
		$options = [];
		if (!empty($node->comment_count)) {
			$label = format_plural($node->comment_count, '1 comment', '@count comments');
			$options['attributes'] = ['title' => $label];
		}
		$items[] = l($node->title, 'node/' . $node->nid, $options);
	}
	if ($items === []) {
		return false;
	}
	return ['#theme' => 'item_list__node', '#items' => $items, '#title' => $title];
}

if (!function_exists('node_title_list') && anachron_core_is_twelve()) {
	/**
	 * Renders a titled list of node links, as Drupal 7's node_title_list() did.
	 */
	function node_title_list($result, $title = null): array|false
	{
		return anachron_node_title_list($result, $title);
	}
}

/**
 * Returns the read state of a node for the current user, as Drupal 7's node_mark() did.
 *
 * Drupal 12 has no history module, so without history_read() every node counts as read.
 */
function anachron_node_mark($nid, $timestamp): int
{
	if (\Drupal::currentUser()->isAnonymous() || !function_exists('history_read')) {
		return MARK_READ;
	}
	$read = history_read($nid);
	$limit = anachron_request_time() - 30 * 24 * 60 * 60;
	if ($read == 0 && $timestamp > $limit) {
		return MARK_NEW;
	}
	if ($timestamp > $read && $timestamp > $limit) {
		return MARK_UPDATED;
	}
	return MARK_READ;
}

if (!function_exists('node_mark') && anachron_core_is_twelve()) {
	/**
	 * Returns the read state of a node for the current user, as Drupal 7's node_mark() did.
	 */
	function node_mark($nid, $timestamp): int
	{
		return anachron_node_mark($nid, $timestamp);
	}
}

/**
 * Adds the body field to a node type, as Drupal 7's node_add_body_field() did.
 *
 * The form and view displays are set with the instance, so the field shows on the type's pages.
 */
function anachron_node_add_body_field($type, $label = 'Body'): void
{
	if (field_info_field('body') === null) {
		field_create_field(['field_name' => 'body', 'type' => 'text_with_summary']);
	}
	if (field_info_instance('node', 'body', $type->type) !== null) {
		return;
	}
	field_create_instance([
		'field_name' => 'body',
		'entity_type' => 'node',
		'bundle' => $type->type,
		'label' => $label,
		'settings' => ['display_summary' => true],
	]);
	$displays = \Drupal::service('entity_display.repository');
	$displays
		->getFormDisplay('node', $type->type)
		->setComponent('body', ['type' => 'text_textarea_with_summary'])
		->save();
	$displays
		->getViewDisplay('node', $type->type)
		->setComponent('body', ['label' => 'hidden', 'type' => 'text_default'])
		->save();
}

if (!function_exists('node_add_body_field') && anachron_core_is_twelve()) {
	/**
	 * Adds the body field to a node type, as Drupal 7's node_add_body_field() did.
	 */
	function node_add_body_field($type, $label = 'Body'): void
	{
		anachron_node_add_body_field($type, $label);
	}
}

/**
 * Says whether the user may view every node, as Drupal 7's node_access_view_all_nodes() did.
 */
function anachron_node_access_view_all_nodes($account = null): bool
{
	if (!\Drupal::moduleHandler()->hasImplementations('node_grants')) {
		return true;
	}
	$handler = \Drupal::entityTypeManager()->getAccessControlHandler('node');
	return $handler instanceof NodeAccessControlHandlerInterface &&
		$handler->checkAllGrants($account ?? \Drupal::currentUser());
}

if (!function_exists('node_access_view_all_nodes') && anachron_core_is_twelve()) {
	/**
	 * Says whether the user may view every node, as Drupal 7's node_access_view_all_nodes() did.
	 */
	function node_access_view_all_nodes($account = null): bool
	{
		return anachron_node_access_view_all_nodes($account);
	}
}

/**
 * Returns the admin compact mode of the visitor, as Drupal 7's system_admin_compact_mode() did.
 *
 * The cookie wins over the site setting.
 */
function anachron_system_admin_compact_mode(): mixed
{
	$cookie = \Drupal::request()->cookies->get('Drupal_visitor_admin_compact_mode');
	return $cookie ?? variable_get('admin_compact_mode', false);
}

if (!function_exists('system_admin_compact_mode') && anachron_core_is_twelve()) {
	/**
	 * Returns the admin compact mode of the visitor, as Drupal 7's system_admin_compact_mode() did.
	 */
	function system_admin_compact_mode(): mixed
	{
		return anachron_system_admin_compact_mode();
	}
}

/**
 * Returns the first problem with a user name, or null, as Drupal 7's user_validate_name() did.
 */
function anachron_user_validate_name($name): ?string
{
	$violations = \Drupal::service('user.name_validator')->validateName($name);
	return count($violations) > 0 ? (string) $violations[0]->getMessage() : null;
}

if (!function_exists('user_validate_name') && anachron_core_is_twelve()) {
	/**
	 * Returns the first problem with a user name, or null, as Drupal 7's user_validate_name() did.
	 */
	function user_validate_name($name): ?string
	{
		return anachron_user_validate_name($name);
	}
}

/**
 * Says whether a blocked user has the name, as Drupal 7's user_is_blocked() did.
 */
function anachron_user_is_blocked($name): bool
{
	$users = \Drupal::entityTypeManager()
		->getStorage('user')
		->loadByProperties(['name' => $name]);
	$user = reset($users);
	return $user !== false && $user->isBlocked();
}

if (!function_exists('user_is_blocked') && anachron_core_is_twelve()) {
	/**
	 * Says whether a blocked user has the name, as Drupal 7's user_is_blocked() did.
	 */
	function user_is_blocked($name): bool
	{
		return anachron_user_is_blocked($name);
	}
}

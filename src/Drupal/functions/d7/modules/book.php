<?php

/**
 * @file
 * Drupal 7 functions from modules/book.
 */

declare(strict_types=1);

use Drupal\node\NodeInterface;

if (!function_exists('book_get_books')) {
	/**
	 * Lists the published book roots keyed by book ID, as Drupal 7's book_get_books() did.
	 *
	 * Each row is the book table row of a root, with its node type and title. The menu link columns
	 * Drupal 7 joined in are not added here. An absent book table has no books.
	 *
	 * @return array<int|string, array<string, mixed>>
	 *   The book rows keyed by book ID.
	 */
	function book_get_books(): array
	{
		$database = \Drupal::database();
		if (!$database->schema()->tableExists('book')) {
			return [];
		}
		$bids = $database
			->select('book', 'b')
			->distinct()
			->fields('b', ['bid'])
			->execute()
			->fetchCol();
		if ($bids === []) {
			return [];
		}
		$query = $database->select('book', 'b');
		$query->join('node_field_data', 'n', 'b.nid = n.nid');
		$query->addField('n', 'type', 'type');
		$query->addField('n', 'title', 'title');
		$query->fields('b');
		$query->condition('b.nid', $bids, 'IN');
		$query->condition('n.status', 1);
		$query->addTag('node_access');
		$books = [];
		foreach ($query->execute() as $row) {
			$books[$row->bid] = (array) $row;
		}
		return $books;
	}
}

if (!function_exists('book_block_configure')) {
	/**
	 * Returns the book block's configuration form, as Drupal 7's book_block_configure() did.
	 */
	function book_block_configure($delta = '')
	{
		$options = [
			'all pages' => t('Show block on all pages'),
			'book pages' => t('Show block only on book pages'),
		];
		$form = [];
		$form['book_block_mode'] = [
			'#type' => 'radios',
			'#title' => t('Book navigation block display'),
			'#options' => $options,
			'#default_value' => variable_get('book_block_mode', 'all pages'),
			'#description' => t(
				"If <em>Show block on all pages</em> is selected, the block will contain the automatically generated menus for all of the site's books. If <em>Show block only on book pages</em> is selected, the block will contain only the one menu corresponding to the current page's book. In this case, if the current page is not in a book, no block will be displayed. The <em>Page specific visibility settings</em> or other visibility settings can be used in addition to selectively display this block.",
			),
		];
		return $form;
	}
}

if (!function_exists('book_children')) {
	/**
	 * Returns the rendered child pages of a book page, as Drupal 7's book_children() did.
	 *
	 * The children are the book menu links whose parent is this link, in menu order. Drupal 7 found
	 * them by walking the flat book menu; the same rows are read from menu_links here. Returns an empty
	 * string when there are none.
	 */
	function book_children($book_link)
	{
		if (empty($book_link['has_children'])) {
			return '';
		}
		if (!\Drupal::database()->schema()->tableExists('menu_links')) {
			anachron_d7_refuse_call(
				'book_children',
				'the menu_links table is not created, so the child pages cannot be read',
			);
			return '';
		}
		$children = [];
		$rows = db_select('menu_links', 'ml')
			->fields('ml')
			->condition('ml.plid', (int) $book_link['mlid'])
			->condition('ml.module', 'book')
			->orderBy('ml.weight')
			->orderBy('ml.link_title')
			->execute();
		foreach ($rows as $row) {
			$link = (array) $row;
			_menu_link_translate($link);
			$children[] = ['link' => $link, 'below' => ''];
		}
		if ($children === []) {
			return '';
		}
		$elements = menu_tree_output($children);
		return drupal_render($elements);
	}
}

if (!function_exists('book_link_load')) {
	/**
	 * Loads a book menu link, as Drupal 7's book_link_load() did.
	 *
	 * The query joins the book, menu_links and menu_router tables as Drupal 7 did, and the row is
	 * translated for rendering. FALSE is returned when there is no such link, and when a table is
	 * missing, which is recorded as a refusal.
	 */
	function book_link_load($mlid)
	{
		$schema = \Drupal::database()->schema();
		$missing = array_filter(
			['book', 'menu_links', 'menu_router'],
			static fn(string $table): bool => !$schema->tableExists($table),
		);
		if ($missing !== []) {
			anachron_d7_refuse_call(
				'book_link_load',
				'the ' . implode(', ', $missing) . ' table is not created',
			);
			return false;
		}
		$item = db_query(
			'SELECT * FROM {menu_links} ml INNER JOIN {book} b ON b.mlid = ml.mlid LEFT JOIN {menu_router} m ON m.path = ml.router_path WHERE ml.mlid = :mlid',
			[':mlid' => $mlid],
		)->fetchAssoc();
		if (!$item) {
			return false;
		}
		_menu_link_translate($item);
		return $item;
	}
}

if (!function_exists('book_node_delete')) {
	/**
	 * Removes a deleted node's book outline, as Drupal 7's book_node_delete() did.
	 *
	 * The outline row is read from the book table by node ID, since a wrapped node does not carry
	 * $node->book. A top-level page gives each child page's subtree to that child as its book. The menu
	 * link is then deleted and the outline row removed.
	 */
	function book_node_delete($node)
	{
		$entity = anachron_d7_entity_of($node);
		if (!($entity instanceof NodeInterface)) {
			return;
		}
		$schema = \Drupal::database()->schema();
		if (!$schema->tableExists('book') || !$schema->tableExists('menu_links')) {
			anachron_d7_refuse_call(
				'book_node_delete',
				'the book or menu_links table is not created, so the outline is not removed',
			);
			return;
		}
		$nid = (int) $entity->id();
		$book = db_query('SELECT mlid, bid FROM {book} WHERE nid = :nid', [
			':nid' => $nid,
		])->fetchAssoc();
		if (!$book) {
			return;
		}
		$mlid = (int) $book['mlid'];
		if ((int) $book['bid'] === $nid) {
			$children = db_query(
				'SELECT b.nid, b.mlid FROM {menu_links} ml INNER JOIN {book} b ON b.mlid = ml.mlid WHERE ml.plid = :plid',
				[':plid' => $mlid],
			)->fetchAll();
			foreach ($children as $child) {
				db_update('book')
					->fields(['bid' => (int) $child->nid])
					->condition('mlid', anachron_d7_book_subtree((int) $child->mlid), 'IN')
					->condition('bid', $nid)
					->execute();
			}
			db_update('menu_links')
				->fields(['plid' => 0])
				->condition('plid', $mlid)
				->execute();
		}
		menu_link_delete($mlid);
		db_delete('book')->condition('mlid', $mlid)->execute();
	}
}

<?php

/**
 * @file
 * Drupal 7 functions from modules/search.
 */

declare(strict_types=1);

use Drupal\search\SearchIndexInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;

if (!function_exists('anachron_search_index_service')) {
	/**
	 * Returns the search index service, or null when no search module provides it.
	 *
	 * Drupal 12 removed core search; drupal/search provides the service there.
	 */
	function anachron_search_index_service(): ?SearchIndexInterface
	{
		return \Drupal::hasService('search.index') ? \Drupal::service('search.index') : null;
	}
}

if (!function_exists('search_get_info')) {
	/**
	 * Lists the search modules, as Drupal 7's search_get_info() did.
	 *
	 * Modules that still declare hook_search_info() are read through the module handler. Drupal 11
	 * search plugins are listed under their plugin ID. Without $all, only the modules named in the
	 * search_active_modules variable are kept.
	 *
	 * @return array<string, array<string, mixed>>
	 *   Each entry has title, path and module.
	 */
	function search_get_info(bool $all = false): array
	{
		$hooks = [];
		foreach (module_implements('search_info') as $module) {
			$hooks[$module] = (array) call_user_func($module . '_search_info') + [
				'title' => $module,
				'path' => $module,
			];
			$hooks[$module]['module'] = $module;
		}
		if (\Drupal::hasService('plugin.manager.search')) {
			$definitions = \Drupal::service('plugin.manager.search')->getDefinitions();
			foreach ($definitions as $id => $definition) {
				$hooks[$id] = [
					'title' => (string) ($definition['label'] ?? $id),
					'path' => $id,
					'module' => $definition['provider'] ?? $id,
				];
			}
		}
		if ($all) {
			return $hooks;
		}
		return array_intersect_key(
			$hooks,
			array_flip(variable_get('search_active_modules', ['node', 'user'])),
		);
	}
}

if (!function_exists('search_help')) {
	/**
	 * Returns the search module's help text, as Drupal 7's search_help() did.
	 *
	 * Returns the Drupal 7 help text for the three paths the search module answered. Links are plain
	 * paths because url() is not called here. Other paths get an empty string.
	 */
	function search_help($path, $arg)
	{
		switch ($path) {
			case 'admin/help#search':
				$output = '<h3>' . t('About') . '</h3>';
				$output .=
					'<p>' .
					t(
						'The Search module provides the ability to index and search for content by exact keywords, and for users by username or e-mail. For more information, see the online handbook entry for <a href="@search-module">Search module</a>.',
						['@search-module' => 'http://drupal.org/documentation/modules/search/'],
					) .
					'</p>';
				$output .= '<h3>' . t('Uses') . '</h3>';
				$output .= '<dl>';
				$output .= '<dt>' . t('Searching content and users') . '</dt>';
				$output .=
					'<dd>' .
					t(
						'Users with <em>Use search</em> permission can use the search block and <a href="@search">Search page</a>. Users with the <em>View published content</em> permission can search for content containing exact keywords. Users with the <em>View user profiles</em> permission can search for users containing the keyword anywhere in the user name, and users with the <em>Administer users</em> permission can search for users by email address. Additionally, users with <em>Use advanced search</em> permission can find content using more complex search methods and filtering by choosing the <em>Advanced search</em> option on the <a href="@search">Search page</a>.',
						['@search' => '/search'],
					) .
					'</dd>';
				$output .= '<dt>' . t('Indexing content with cron') . '</dt>';
				$output .=
					'<dd>' .
					t(
						'To provide keyword searching, the search engine maintains an index of words found in the content and its fields, along with text added to your content by other modules (such as comments from the core Comment module, and taxonomy terms from the core Taxonomy module). To build and maintain this index, a correctly configured <a href="@cron">cron maintenance task</a> is required. Users with <em>Administer search</em> permission can further configure the cron settings on the <a href="@searchsettings">Search settings page</a>.',
						[
							'@cron' => 'http://drupal.org/cron',
							'@searchsettings' => '/admin/config/search/settings',
						],
					) .
					'</dd>';
				$output .= '<dt>' . t('Content reindexing') . '</dt>';
				$output .=
					'<dd>' .
					t(
						'Content-related actions on your site (creating, editing, or deleting content and comments) automatically cause affected content items to be marked for indexing or reindexing at the next cron run. When content is marked for reindexing, the previous content remains in the index until cron runs, at which time it is replaced by the new content. Unlike content-related actions, actions related to the structure of your site do not cause affected content to be marked for reindexing. Examples of structure-related actions that affect content include deleting or editing taxonomy terms, enabling or disabling modules that add text to content (such as Taxonomy, Comment, and field-providing modules), and modifying the fields or display parameters of your content types. If you take one of these actions and you want to ensure that the search index is updated to reflect your changed site structure, you can mark all content for reindexing by clicking the "Re-index site" button on the <a href="@searchsettings">Search settings page</a>. If you have a lot of content on your site, it may take several cron runs for the content to be reindexed.',
						['@searchsettings' => '/admin/config/search/settings'],
					) .
					'</dd>';
				$output .= '<dt>' . t('Configuring search settings') . '</dt>';
				$output .=
					'<dd>' .
					t(
						'Indexing behavior can be adjusted using the <a href="@searchsettings">Search settings page</a>. Users with <em>Administer search</em> permission can control settings such as the <em>Number of items to index per cron run</em>, <em>Indexing settings</em> (word length), <em>Active search modules</em>, and <em>Content ranking</em>, which lets you adjust the priority in which indexed content is returned in results.',
						['@searchsettings' => '/admin/config/search/settings'],
					) .
					'</dd>';
				$output .= '<dt>' . t('Search block') . '</dt>';
				$output .=
					'<dd>' .
					t(
						'The Search module includes a default <em>Search form</em> block, which can be enabled and configured on the <a href="@blocks">Blocks administration page</a>. The block is available to users with the <em>Search content</em> permission.',
						['@blocks' => '/admin/structure/block'],
					) .
					'</dd>';
				$output .= '<dt>' . t('Extending Search module') . '</dt>';
				$output .=
					'<dd>' .
					t(
						'By default, the Search module only supports exact keyword matching in content searches. You can modify this behavior by installing a language-specific stemming module for your language (such as <a href="http://drupal.org/project/porterstemmer">Porter Stemmer</a> for American English), which allows words such as walk, walking, and walked to be matched in the Search module. Another approach is to use a third-party search technology with stemming or partial word matching features built in, such as <a href="http://drupal.org/project/apachesolr">Apache Solr</a> or <a href="http://drupal.org/project/sphinx">Sphinx</a>. These and other <a href="@contrib-search">search-related contributed modules</a> can be downloaded by visiting Drupal.org.',
						[
							'@contrib-search' =>
								'http://drupal.org/project/modules?filters=tid%3A105',
						],
					) .
					'</dd>';
				$output .= '</dl>';
				return $output;

			case 'admin/config/search/settings':
				return '<p>' .
					t(
						'The search engine maintains an index of words found in your site\'s content. To build and maintain this index, a correctly configured <a href="@cron">cron maintenance task</a> is required. Indexing behavior can be adjusted using the settings below.',
						['@cron' => '/admin/reports/status'],
					) .
					'</p>';

			case 'search#noresults':
				return t('<ul>
<li>Check if your spelling is correct.</li>
<li>Remove quotes around phrases to search for each word individually. <em>bike shed</em> will often show more results than <em>&quot;bike shed&quot;</em>.</li>
<li>Consider loosening your query with <em>OR</em>. <em>bike OR shed</em> will often show more results than <em>bike shed</em>.</li>
</ul>');
		}
		return '';
	}
}

if (!function_exists('search_get_default_module_info')) {
	/**
	 * Returns the info of the default search module, as Drupal 7's search_get_default_module_info() did.
	 */
	function search_get_default_module_info()
	{
		$info = search_get_info();
		$default = variable_get('search_default_module', 'node');
		if (isset($info[$default])) {
			return $info[$default];
		}
		return reset($info);
	}
}

if (!function_exists('_search_menu_access')) {
	/**
	 * Checks access to a search tab, as Drupal 7's _search_menu_access() did.
	 *
	 * A module with a search_access() hook decides for itself; without one, the search content
	 * permission decides.
	 */
	function _search_menu_access($name): bool
	{
		return user_access('search content') &&
			(!function_exists($name . '_search_access') || module_invoke($name, 'search_access'));
	}
}

if (!function_exists('search_reindex')) {
	/**
	 * Clears part of the search index, as Drupal 7's search_reindex() did.
	 *
	 * Without a module and an ID the whole index is cleared and the search_reset hook runs. The
	 * $reindex flag is not used: Drupal 11 keeps no separate link table that it would protect.
	 */
	function search_reindex($sid = null, $module = null, $reindex = false)
	{
		$full = $module === null && $sid === null;
		if ($full) {
			module_invoke_all('search_reset');
		}
		$index = anachron_search_index_service();
		if ($index === null) {
			CompatibilityRecord::note(
				'search_reindex()',
				CompatibilityRecord::REFUSED,
				'no search module is installed, so the index was not cleared; Drupal 12 needs drupal/search',
			);
			return;
		}
		if ($full) {
			$index->clear();
			return;
		}
		$index->clear($module === null ? null : anachron_search_type($module), $sid);
	}
}

if (!function_exists('search_expression_insert')) {
	/**
	 * Replaces an option in a search expression, as Drupal 7's search_expression_insert() did.
	 */
	function search_expression_insert($expression, $option, $value = null)
	{
		$expression = trim(preg_replace('/(^| )' . $option . ':[^ ]*/i', '', $expression));
		if (isset($value)) {
			$expression .= ' ' . $option . ':' . trim($value);
		}
		return $expression;
	}
}

if (!function_exists('search_data')) {
	/**
	 * Runs a search module's search and returns its results, as Drupal 7's search_data() did.
	 */
	function search_data($keys, $module, $conditions = null)
	{
		if (!module_hook($module, 'search_execute')) {
			return null;
		}
		$results = module_invoke($module, 'search_execute', $keys, $conditions);
		if (module_hook($module, 'search_page')) {
			return module_invoke($module, 'search_page', $results);
		}
		return [
			'#theme' => 'search_results',
			'#results' => $results,
			'#module' => $module,
		];
	}
}

if (!function_exists('anachron_search_type')) {
	/**
	 * Maps a Drupal 7 search type to the type Drupal 11 stores it under.
	 *
	 * Drupal 7 stored node text as 'node'; Drupal 11's node search plugin stores it as 'node_search'. The
	 * search index and the converted views query both read the type through this function.
	 */
	function anachron_search_type(string $type): string
	{
		return $type === 'node' ? 'node_search' : $type;
	}
}

if (!function_exists('search_index')) {
	/**
	 * Adds a text to the search index, as Drupal 7's search_index() did.
	 *
	 * The text is indexed through Drupal 11's search index service in the current language. That
	 * service keeps Drupal 7's tag weights, including the weight of link text ('a'). Drupal 7 also
	 * counted links between nodes in its search_node_links table; Drupal 11 has no such table, so
	 * that count is not kept.
	 */
	function search_index($sid, $module, $text)
	{
		$index = anachron_search_index_service();
		if ($index === null) {
			CompatibilityRecord::note(
				'search_index()',
				CompatibilityRecord::REFUSED,
				'no search module is installed, so the text was not indexed; Drupal 12 needs drupal/search',
			);
			return;
		}
		$langcode = \Drupal::languageManager()->getCurrentLanguage()->getId();
		$index->index(anachron_search_type($module), $sid, $langcode, $text);
	}
}

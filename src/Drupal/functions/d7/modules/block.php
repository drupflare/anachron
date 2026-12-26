<?php

/**
 * @file
 * Drupal 7 functions from modules/block.
 */

declare(strict_types=1);

if (!function_exists('_block_rehash')) {
	/**
	 * Returns the blocks the modules declare, as Drupal 7's _block_rehash() did.
	 *
	 * Drupal 7 also wrote them to the block table. Drupal 11 places blocks as config, and that
	 * write is not done here.
	 *
	 * @param string|null $theme
	 *   The theme. Defaults to the active theme.
	 *
	 * @return array
	 *   Block definitions keyed by module, then delta.
	 */
	function _block_rehash($theme = null)
	{
		$theme ??= \Drupal::theme()->getActiveTheme()->getName();
		$blocks = [];
		foreach (module_implements('block_info') as $module) {
			$hook = $module . '_block_info';
			foreach ((array) $hook() as $delta => $block) {
				$block['module'] = $module;
				$block['delta'] = $delta;
				$block['theme'] = $theme;
				$blocks[$module][$delta] = $block;
			}
		}
		return $blocks;
	}
}

if (!function_exists('block_custom_block_get')) {
	/**
	 * Returns a custom block's row, as Drupal 7's block_custom_block_get() did.
	 *
	 * @param int $bid
	 *   The block ID.
	 *
	 * @return array|false
	 *   The 'bid', 'info', 'body' and 'format' values, or false when the block does not exist.
	 */
	function block_custom_block_get($bid)
	{
		$block = \Drupal::entityTypeManager()->getStorage('block_content')->load($bid);
		if (!$block) {
			return false;
		}
		$body = $block->hasField('body') ? $block->get('body') : null;
		$has_body = $body && !$body->isEmpty();
		return [
			'bid' => (int) $block->id(),
			'info' => (string) $block->label(),
			'body' => $has_body ? (string) $body->value : '',
			'format' => $has_body ? $body->format : null,
		];
	}
}

if (!function_exists('block_admin_configure')) {
	/**
	 * Builds the configuration form of a block, as Drupal 7's block_admin_configure() did, in part.
	 *
	 * The title field and the module's own block settings are included. The region settings and the
	 * submit handler are not ported: Drupal 11 places blocks through the block layout, and this form
	 * does not save anything.
	 *
	 * @param array $form
	 *   The form.
	 * @param array $form_state
	 *   The form state.
	 * @param string $module
	 *   The module that defines the block.
	 * @param string $delta
	 *   The block delta.
	 *
	 * @return array
	 *   The form.
	 */
	function block_admin_configure($form, &$form_state, $module, $delta)
	{
		$form['module'] = ['#type' => 'value', '#value' => $module];
		$form['delta'] = ['#type' => 'value', '#value' => $delta];

		$info = module_invoke($module, 'block_info');
		if (isset($info[$delta])) {
			drupal_set_title(
				_anachron_d7_translate("'%name' block", ['%name' => $info[$delta]['info']]),
			);
		}

		$form['settings']['title'] = [
			'#type' => 'textfield',
			'#title' => _anachron_d7_translate('Block title'),
			'#maxlength' => 255,
			'#description' => _anachron_d7_translate(
				'Override the default title for the block. Use <em>!placeholder</em> to display no title, or leave blank to use the default block title.',
				['!placeholder' => '&lt;none&gt;'],
			),
			'#default_value' => '',
			'#weight' => -19,
		];

		if ($settings = module_invoke($module, 'block_configure', $delta)) {
			foreach ($settings as $k => $v) {
				$form['settings'][$k] = $v;
			}
		}
		return $form;
	}
}

if (!function_exists('_block_render_blocks')) {
	/**
	 * Renders the visible blocks of a region, as Drupal 7's _block_render_blocks() did.
	 *
	 * Block output is not cached here; Drupal 11 caches the render arrays itself.
	 *
	 * @param object[] $region_blocks
	 *   The block objects of one region.
	 *
	 * @return object[]
	 *   The visible blocks, keyed by module and delta.
	 */
	function _block_render_blocks($region_blocks)
	{
		foreach ($region_blocks as $key => $block) {
			if (isset($block->content)) {
				continue;
			}
			unset($region_blocks[$key]);

			$array = module_invoke($block->module, 'block_view', $block->delta);
			$delta = str_replace('-', '_', $block->delta);
			drupal_alter(['block_view', "block_view_{$block->module}_{$delta}"], $array, $block);

			if (isset($array) && is_array($array)) {
				foreach ($array as $k => $v) {
					$block->$k = $v;
				}
			}
			if (isset($block->content) && $block->content) {
				if (is_string($block->content)) {
					$block->content = ['#markup' => $block->content];
				}
				if ($block->title) {
					$block->subject = $block->title == '<none>' ? '' : check_plain($block->title);
				}
				if (!isset($block->subject)) {
					$block->subject = '';
				}
				$region_blocks["{$block->module}_{$block->delta}"] = $block;
			}
		}
		return $region_blocks;
	}
}

if (!function_exists('block_load')) {
	/**
	 * Returns a block's row, as Drupal 7's block_load() did.
	 *
	 * A block with no row comes back as a stub with its module and delta, as Drupal 7 returned it.
	 *
	 * @param string $module
	 *   The module that defines the block.
	 * @param string $delta
	 *   The block delta.
	 *
	 * @return object
	 *   The first matching {block} row, or a stub.
	 */
	function block_load($module, $delta)
	{
		$block = null;
		if (isset($delta)) {
			$block = db_query('SELECT * FROM {block} WHERE module = :module AND delta = :delta', [
				':module' => $module,
				':delta' => $delta,
			])->fetchObject();
		}
		if (empty($block)) {
			$block = new \stdClass();
			$block->module = $module;
			$block->delta = $delta;
		}
		return $block;
	}
}

if (!function_exists('_block_get_renderable_array')) {
	/**
	 * Turns rendered blocks into a render array, as Drupal 7's _block_get_renderable_array() did.
	 *
	 * @param array<string, object> $list
	 *   Blocks from _block_render_blocks().
	 *
	 * @return array<string, mixed>
	 *   The render array, one entry per block.
	 */
	function _block_get_renderable_array($list = [])
	{
		$weight = 0;
		$build = [];
		foreach ($list as $key => $block) {
			$content = $block->content ?? '';
			unset($block->content);
			$build[$key] = is_array($content) ? $content : ['#markup' => $content];
			$build[$key] += [
				'#block' => $block,
				'#weight' => ++$weight,
				'#theme_wrappers' => ['block'],
			];
		}
		$build['#sorted'] = true;
		return $build;
	}
}

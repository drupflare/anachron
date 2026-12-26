<?php

declare(strict_types=1);

function anachron_via__views_query_tag_alter_condition($query, &$conditions, $substitutions)
{
	if (function_exists('anachron__views_query_tag_alter_condition')) {
		return anachron__views_query_tag_alter_condition($query, $conditions, $substitutions);
	}
	return _views_query_tag_alter_condition($query, $conditions, $substitutions);
}

function anachron_via_media_install()
{
	if (function_exists('anachron_media_install')) {
		return anachron_media_install();
	}
	return media_install();
}

function anachron_via_template_preprocess_views_exposed_form(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_exposed_form')) {
		return anachron_template_preprocess_views_exposed_form($vars);
	}
	return template_preprocess_views_exposed_form($vars);
}

function anachron_via_template_preprocess_views_ui_display_tab_bucket(&$variables)
{
	if (function_exists('anachron_template_preprocess_views_ui_display_tab_bucket')) {
		return anachron_template_preprocess_views_ui_display_tab_bucket($variables);
	}
	return template_preprocess_views_ui_display_tab_bucket($variables);
}

function anachron_via_template_preprocess_views_ui_display_tab_setting(&$variables)
{
	if (function_exists('anachron_template_preprocess_views_ui_display_tab_setting')) {
		return anachron_template_preprocess_views_ui_display_tab_setting($variables);
	}
	return template_preprocess_views_ui_display_tab_setting($variables);
}

function anachron_via_template_preprocess_views_ui_view_preview_section(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_ui_view_preview_section')) {
		return anachron_template_preprocess_views_ui_view_preview_section($vars);
	}
	return template_preprocess_views_ui_view_preview_section($vars);
}

function anachron_via_template_preprocess_views_view(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_view')) {
		return anachron_template_preprocess_views_view($vars);
	}
	return template_preprocess_views_view($vars);
}

function anachron_via_template_preprocess_views_view_field(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_view_field')) {
		return anachron_template_preprocess_views_view_field($vars);
	}
	return template_preprocess_views_view_field($vars);
}

function anachron_via_template_preprocess_views_view_fields(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_view_fields')) {
		return anachron_template_preprocess_views_view_fields($vars);
	}
	return template_preprocess_views_view_fields($vars);
}

function anachron_via_template_preprocess_views_view_grid(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_view_grid')) {
		return anachron_template_preprocess_views_view_grid($vars);
	}
	return template_preprocess_views_view_grid($vars);
}

function anachron_via_template_preprocess_views_view_grouping(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_view_grouping')) {
		return anachron_template_preprocess_views_view_grouping($vars);
	}
	return template_preprocess_views_view_grouping($vars);
}

function anachron_via_template_preprocess_views_view_list(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_view_list')) {
		return anachron_template_preprocess_views_view_list($vars);
	}
	return template_preprocess_views_view_list($vars);
}

function anachron_via_template_preprocess_views_view_row_rss(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_view_row_rss')) {
		return anachron_template_preprocess_views_view_row_rss($vars);
	}
	return template_preprocess_views_view_row_rss($vars);
}

function anachron_via_template_preprocess_views_view_rss(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_view_rss')) {
		return anachron_template_preprocess_views_view_rss($vars);
	}
	return template_preprocess_views_view_rss($vars);
}

function anachron_via_template_preprocess_views_view_summary(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_view_summary')) {
		return anachron_template_preprocess_views_view_summary($vars);
	}
	return template_preprocess_views_view_summary($vars);
}

function anachron_via_template_preprocess_views_view_summary_unformatted(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_view_summary_unformatted')) {
		return anachron_template_preprocess_views_view_summary_unformatted($vars);
	}
	return template_preprocess_views_view_summary_unformatted($vars);
}

function anachron_via_template_preprocess_views_view_table(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_view_table')) {
		return anachron_template_preprocess_views_view_table($vars);
	}
	return template_preprocess_views_view_table($vars);
}

function anachron_via_template_preprocess_views_view_unformatted(&$vars)
{
	if (function_exists('anachron_template_preprocess_views_view_unformatted')) {
		return anachron_template_preprocess_views_view_unformatted($vars);
	}
	return template_preprocess_views_view_unformatted($vars);
}

function anachron_via_views_add_contextual_links(&$render_element, $location, $view, $display_id)
{
	if (function_exists('anachron_views_add_contextual_links')) {
		return anachron_views_add_contextual_links($render_element, $location, $view, $display_id);
	}
	return views_add_contextual_links($render_element, $location, $view, $display_id);
}

function anachron_via_views_element_validate_tags($element, &$form_state)
{
	if (function_exists('anachron_views_element_validate_tags')) {
		return anachron_views_element_validate_tags($element, $form_state);
	}
	return views_element_validate_tags($element, $form_state);
}

function anachron_via_views_embed_view($name, $display_id = 'default')
{
	// drupal 7 passes any further arguments to the view
	return call_user_func_array(
		function_exists('anachron_views_embed_view')
			? 'anachron_views_embed_view'
			: 'views_embed_view',
		func_get_args(),
	);
}

function &anachron_via_views_get_current_view()
{
	if (function_exists('anachron_views_get_current_view')) {
		return anachron_views_get_current_view();
	}
	return views_get_current_view();
}

function anachron_via_views_get_view_result($name, $display_id = null)
{
	// drupal 7 passes any further arguments to the view
	return call_user_func_array(
		function_exists('anachron_views_get_view_result')
			? 'anachron_views_get_view_result'
			: 'views_get_view_result',
		func_get_args(),
	);
}

function anachron_via_views_install()
{
	if (function_exists('anachron_views_install')) {
		return anachron_views_install();
	}
	return views_install();
}

function anachron_via_views_invalidate_cache($cid = '*')
{
	if (function_exists('anachron_views_invalidate_cache')) {
		return anachron_views_invalidate_cache($cid);
	}
	return views_invalidate_cache($cid);
}

function &anachron_via_views_set_current_view($view = null)
{
	if (function_exists('anachron_views_set_current_view')) {
		return anachron_views_set_current_view($view);
	}
	return views_set_current_view($view);
}

function anachron_via_views_ui_add_ajax_trigger(&$wrapping_element, $trigger_key, $refresh_parents)
{
	if (function_exists('anachron_views_ui_add_ajax_trigger')) {
		return anachron_views_ui_add_ajax_trigger(
			$wrapping_element,
			$trigger_key,
			$refresh_parents,
		);
	}
	return views_ui_add_ajax_trigger($wrapping_element, $trigger_key, $refresh_parents);
}

function anachron_via_views_ui_add_ajax_wrapper($element, &$form_state)
{
	if (function_exists('anachron_views_ui_add_ajax_wrapper')) {
		return anachron_views_ui_add_ajax_wrapper($element, $form_state);
	}
	return views_ui_add_ajax_wrapper($element, $form_state);
}

function anachron_via_views_ui_add_limited_validation($element, &$form_state)
{
	if (function_exists('anachron_views_ui_add_limited_validation')) {
		return anachron_views_ui_add_limited_validation($element, $form_state);
	}
	return views_ui_add_limited_validation($element, $form_state);
}

function anachron_via_views_ui_ajax_update_form($form, $form_state)
{
	if (function_exists('anachron_views_ui_ajax_update_form')) {
		return anachron_views_ui_ajax_update_form($form, $form_state);
	}
	return views_ui_ajax_update_form($form, $form_state);
}

function anachron_via_views_ui_build_form_url($form_state)
{
	if (function_exists('anachron_views_ui_build_form_url')) {
		return anachron_views_ui_build_form_url($form_state);
	}
	return views_ui_build_form_url($form_state);
}

function anachron_via_views_ui_contextual_links_suppress($set = null)
{
	if (function_exists('anachron_views_ui_contextual_links_suppress')) {
		return anachron_views_ui_contextual_links_suppress($set);
	}
	return views_ui_contextual_links_suppress($set);
}

function anachron_via_views_ui_contextual_links_suppress_pop()
{
	if (function_exists('anachron_views_ui_contextual_links_suppress_pop')) {
		return anachron_views_ui_contextual_links_suppress_pop();
	}
	return views_ui_contextual_links_suppress_pop();
}

function anachron_via_views_ui_contextual_links_suppress_push()
{
	if (function_exists('anachron_views_ui_contextual_links_suppress_push')) {
		return anachron_views_ui_contextual_links_suppress_push();
	}
	return views_ui_contextual_links_suppress_push();
}

function anachron_via_views_ui_form_button_was_clicked($element, &$form_state)
{
	if (function_exists('anachron_views_ui_form_button_was_clicked')) {
		return anachron_views_ui_form_button_was_clicked($element, $form_state);
	}
	return views_ui_form_button_was_clicked($element, $form_state);
}

function anachron_via_views_ui_nojs_submit($form, &$form_state)
{
	if (function_exists('anachron_views_ui_nojs_submit')) {
		return anachron_views_ui_nojs_submit($form, $form_state);
	}
	return views_ui_nojs_submit($form, $form_state);
}

function anachron_via_views_ui_standard_display_dropdown(&$form, &$form_state, $section)
{
	if (function_exists('anachron_views_ui_standard_display_dropdown')) {
		return anachron_views_ui_standard_display_dropdown($form, $form_state, $section);
	}
	return views_ui_standard_display_dropdown($form, $form_state, $section);
}

function anachron_via_views_ui_view_preview_section_display_category_links($view, $type, $title)
{
	if (function_exists('anachron_views_ui_view_preview_section_display_category_links')) {
		return anachron_views_ui_view_preview_section_display_category_links($view, $type, $title);
	}
	return views_ui_view_preview_section_display_category_links($view, $type, $title);
}

function anachron_via_views_ui_view_preview_section_handler_links($view, $type, $title = false)
{
	if (function_exists('anachron_views_ui_view_preview_section_handler_links')) {
		return anachron_views_ui_view_preview_section_handler_links($view, $type, $title);
	}
	return views_ui_view_preview_section_handler_links($view, $type, $title);
}

function anachron_via_views_ui_view_preview_section_rows_links($view)
{
	if (function_exists('anachron_views_ui_view_preview_section_rows_links')) {
		return anachron_views_ui_view_preview_section_rows_links($view);
	}
	return views_ui_view_preview_section_rows_links($view);
}

function anachron_via_views_view_is_disabled($view)
{
	if (function_exists('anachron_views_view_is_disabled')) {
		return anachron_views_view_is_disabled($view);
	}
	return views_view_is_disabled($view);
}

function anachron_via_views_view_is_enabled($view)
{
	if (function_exists('anachron_views_view_is_enabled')) {
		return anachron_views_view_is_enabled($view);
	}
	return views_view_is_enabled($view);
}

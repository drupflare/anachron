<?php

/**
 * @file
 * Drupal 7 functions from includes/ajax.
 */

declare(strict_types=1);

use Drupal\Core\Ajax\AppendCommand;
use Drupal\Core\Ajax\ChangedCommand;
use Drupal\Core\Ajax\CssCommand;
use Drupal\Core\Ajax\HtmlCommand;
use Drupal\Core\Ajax\PrependCommand;
use Drupal\Core\Ajax\RemoveCommand;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Render\Element\RenderElementBase;
use Drupflare\Anachron\Drupal\Form\ArrayAccessFormState;
use Drupflare\Anachron\Drupal\Render\AttachmentResponseSubscriber;

if (!function_exists('ajax_command_replace')) {
	/**
	 * Builds an insert command that replaces matched elements, as Drupal 7's ajax_command_replace() did.
	 *
	 * @param string|null $selector
	 *   A jQuery selector string.
	 * @param mixed $html
	 *   The content to insert.
	 * @param array|null $settings
	 *   Settings for this command only.
	 *
	 * @return array
	 *   The command for an Ajax response.
	 */
	function ajax_command_replace($selector, $html, $settings = null)
	{
		return (new ReplaceCommand($selector, $html, $settings))->render();
	}
}

if (!function_exists('ajax_command_html')) {
	/**
	 * Builds an insert command that sets the HTML of matched elements, as Drupal 7's ajax_command_html() did.
	 *
	 * @param string|null $selector
	 *   A jQuery selector string.
	 * @param mixed $html
	 *   The content to insert.
	 * @param array|null $settings
	 *   Settings for this command only.
	 *
	 * @return array
	 *   The command for an Ajax response.
	 */
	function ajax_command_html($selector, $html, $settings = null)
	{
		return (new HtmlCommand($selector, $html, $settings))->render();
	}
}

if (!function_exists('ajax_command_prepend')) {
	/**
	 * Builds an insert command that prepends content, as Drupal 7's ajax_command_prepend() did.
	 *
	 * @param string|null $selector
	 *   A jQuery selector string.
	 * @param mixed $html
	 *   The content to insert.
	 * @param array|null $settings
	 *   Settings for this command only.
	 *
	 * @return array
	 *   The command for an Ajax response.
	 */
	function ajax_command_prepend($selector, $html, $settings = null)
	{
		return (new PrependCommand($selector, $html, $settings))->render();
	}
}

if (!function_exists('ajax_command_append')) {
	/**
	 * Builds an insert command that appends content, as Drupal 7's ajax_command_append() did.
	 *
	 * @param string|null $selector
	 *   A jQuery selector string.
	 * @param mixed $html
	 *   The content to insert.
	 * @param array|null $settings
	 *   Settings for this command only.
	 *
	 * @return array
	 *   The command for an Ajax response.
	 */
	function ajax_command_append($selector, $html, $settings = null)
	{
		return (new AppendCommand($selector, $html, $settings))->render();
	}
}

if (!function_exists('ajax_command_remove')) {
	/**
	 * Builds a command that removes matched elements, as Drupal 7's ajax_command_remove() did.
	 *
	 * @param string|null $selector
	 *   A jQuery selector string.
	 *
	 * @return array
	 *   The command for an Ajax response.
	 */
	function ajax_command_remove($selector)
	{
		return (new RemoveCommand($selector))->render();
	}
}

if (!function_exists('ajax_command_changed')) {
	/**
	 * Builds a command that marks matched elements as changed, as Drupal 7's ajax_command_changed() did.
	 *
	 * @param string|null $selector
	 *   A jQuery selector string.
	 * @param string $asterisk
	 *   An optional selector inside $selector that gets an asterisk appended.
	 *
	 * @return array
	 *   The command for an Ajax response.
	 */
	function ajax_command_changed($selector, $asterisk = '')
	{
		return (new ChangedCommand($selector, $asterisk))->render();
	}
}

if (!function_exists('ajax_command_css')) {
	/**
	 * Builds a command that applies CSS to matched elements, as Drupal 7's ajax_command_css() did.
	 *
	 * @param string|null $selector
	 *   A jQuery selector string.
	 * @param array $argument
	 *   Key/value pairs of CSS properties.
	 *
	 * @return array
	 *   The command for an Ajax response.
	 */
	function ajax_command_css($selector, $argument)
	{
		return (new CssCommand($selector, $argument))->render();
	}
}

if (!function_exists('ajax_render')) {
	/**
	 * Renders Ajax commands as JSON, as Drupal 7's ajax_render() did.
	 *
	 * Drupal settings added with drupal_add_js() go out as a settings command. The CSS and
	 * JavaScript diff that Drupal 7 computed from the page state is not made, so files already
	 * on the page are not filtered out.
	 *
	 * @param array $commands
	 *   The commands built with the ajax_command_*() functions.
	 *
	 * @return string
	 *   The JSON encoded commands.
	 */
	function ajax_render($commands = [])
	{
		drupal_alter('ajax_render', $commands);
		$settings = Drupal::getContainer()
			->get(AttachmentResponseSubscriber::class)
			->drupalSettings();
		if ($settings !== []) {
			array_unshift($commands, [
				'command' => 'settings',
				'merge' => true,
				'settings' => $settings,
			]);
		}
		return drupal_json_encode($commands);
	}
}

if (!function_exists('ajax_footer')) {
	/**
	 * Runs the exit hooks and saves the session after an Ajax request, as Drupal 7's ajax_footer() did.
	 */
	function ajax_footer()
	{
		if (!defined('MAINTENANCE_MODE') || MAINTENANCE_MODE !== 'update') {
			Drupal::moduleHandler()->invokeAll('exit');
		}
		drupal_session_commit();
	}
}

if (!function_exists('ajax_command_alert')) {
	/**
	 * Creates the Ajax 'alert' command, as Drupal 7's ajax_command_alert() did.
	 *
	 * @param string $text
	 *   The text to show in the alert box.
	 *
	 * @return array
	 *   A command array for ajax_render().
	 */
	function ajax_command_alert($text)
	{
		return ['command' => 'alert', 'text' => $text];
	}
}

if (!function_exists('ajax_command_insert')) {
	/**
	 * Creates the Ajax 'insert' command, as Drupal 7's ajax_command_insert() did.
	 *
	 * @param string|null $selector
	 *   A jQuery selector string, or null for a response to an #ajax element.
	 * @param mixed $html
	 *   The data to insert.
	 * @param array|null $settings
	 *   Optional settings for this command only.
	 *
	 * @return array
	 *   A command array for ajax_render().
	 */
	function ajax_command_insert($selector, $html, $settings = null)
	{
		return [
			'command' => 'insert',
			'method' => null,
			'selector' => $selector,
			'data' => $html,
			'settings' => $settings,
		];
	}
}

if (!function_exists('ajax_command_restripe')) {
	/**
	 * Creates the Ajax 'restripe' command, as Drupal 7's ajax_command_restripe() did.
	 *
	 * @param string $selector
	 *   A jQuery selector string for the table to restripe.
	 *
	 * @return array
	 *   A command array for ajax_render().
	 */
	function ajax_command_restripe($selector)
	{
		return ['command' => 'restripe', 'selector' => $selector];
	}
}

if (!function_exists('ajax_get_form')) {
	/**
	 * Rebuilds a cached form for an Ajax request, as Drupal 7's ajax_get_form() did.
	 *
	 * An unknown form build ID is logged and ends the request, as in Drupal 7. The commands
	 * are always empty: Drupal 11 never replaces the build ID of a cached form, so there is no
	 * update_build_id command to send.
	 *
	 * @return array
	 *   The form, the form state, the form ID, the form build ID and the commands, in that order.
	 */
	function ajax_get_form()
	{
		$form_build_id = \Drupal::request()->request->get('form_build_id', '');
		$state = new ArrayAccessFormState();
		$form = \Drupal::service('form_cache')->getCache($form_build_id, $state);
		if (!$form) {
			watchdog('ajax', 'Invalid form POST data.', [], WATCHDOG_WARNING);
			drupal_exit();
		}
		$form_state = array_replace(
			form_state_defaults(),
			_anachron_d7_form_state_array($state, []),
			[
				'no_redirect' => true,
				'rebuild_info' => ['copy' => ['#build_id' => true, '#action' => true]],
				'input' => \Drupal::request()->request->all(),
			],
		);
		return [$form, $form_state, $form['#form_id'], $form_build_id, []];
	}
}

if (!function_exists('ajax_command_invoke')) {
	/**
	 * Builds a command that calls a jQuery method, as Drupal 7's ajax_command_invoke() did.
	 *
	 * @param string|null $selector
	 *   A jQuery selector string.
	 * @param string $method
	 *   The jQuery method to call.
	 * @param array $arguments
	 *   Arguments for the method.
	 *
	 * @return array
	 *   The command for an Ajax response.
	 */
	function ajax_command_invoke($selector, $method, array $arguments = [])
	{
		return [
			'command' => 'invoke',
			'selector' => $selector,
			'method' => $method,
			'arguments' => $arguments,
		];
	}
}

if (!function_exists('ajax_command_after')) {
	/**
	 * Builds an insert command that places HTML after matched elements, as Drupal 7's ajax_command_after() did.
	 *
	 * @param string|null $selector
	 *   A jQuery selector string.
	 * @param mixed $html
	 *   The content to insert.
	 * @param array|null $settings
	 *   Settings for this command only.
	 *
	 * @return array
	 *   The command for an Ajax response.
	 */
	function ajax_command_after($selector, $html, $settings = null)
	{
		return [
			'command' => 'insert',
			'method' => 'after',
			'selector' => $selector,
			'data' => $html,
			'settings' => $settings,
		];
	}
}

if (!function_exists('ajax_deliver')) {
	/**
	 * Prints the Ajax response for a page callback result, as Drupal 7's ajax_deliver() did.
	 *
	 * Uploads through an iframe get the JSON inside a textarea, as Drupal 7 sent them.
	 *
	 * @param mixed $pageCallbackResult
	 *   The result of the page callback.
	 */
	function ajax_deliver($pageCallbackResult)
	{
		$iframeUpload = (bool) \Drupal::request()->request->get('ajax_iframe_upload');

		if (drupal_get_http_header('Content-Type') === null) {
			drupal_add_http_header(
				'Content-Type',
				$iframeUpload ? 'text/html; charset=utf-8' : 'application/json; charset=utf-8',
			);
		}

		_anachron_d7_ajax_verification_header();

		$commands = _anachron_d7_ajax_prepare_response($pageCallbackResult);
		$json = ajax_render($commands);
		print $iframeUpload ? '<textarea>' . $json . '</textarea>' : $json;

		ajax_footer();
	}
}

if (!function_exists('ajax_process_form')) {
	/**
	 * Adds an element's Ajax behavior, as Drupal 7's ajax_process_form() did.
	 */
	function ajax_process_form($element, &$form_state = null, &$complete_form = [])
	{
		return RenderElementBase::processAjaxForm($element, $form_state, $complete_form);
	}
}

if (!function_exists('ajax_pre_render_element')) {
	/**
	 * Attaches an element's Ajax settings, as Drupal 7's ajax_pre_render_element() did.
	 */
	function ajax_pre_render_element($element)
	{
		return RenderElementBase::preRenderAjaxForm($element);
	}
}

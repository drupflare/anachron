<?php

/**
 * @file
 * Drupal 7 functions from includes and modules that Drupal 11 and Drupal 12 core do not define.
 *
 * A function with a Drupal 11 equivalent is ported to it. A function with none records a refusal
 * and returns what Drupal 7 returned on its no-op path, or the element unchanged.
 */

declare(strict_types=1);

use Drupal\image\Entity\ImageStyle;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupflare\Anachron\Php\CompatibilityRecord;

if (!function_exists('_drupal_http_use_proxy')) {
	/**
	 * Says whether a request to a host goes through the HTTP proxy, as Drupal 7's _drupal_http_use_proxy() did.
	 */
	function _drupal_http_use_proxy($host)
	{
		$proxy_exceptions = variable_get('proxy_exceptions', ['localhost', '127.0.0.1']);
		return !in_array(strtolower($host), $proxy_exceptions, true);
	}
}

if (!function_exists('_registry_check_code')) {
	/**
	 * Says whether a class, interface or trait exists, as Drupal 7's _registry_check_code() did.
	 *
	 * Drupal 11 autoloads code, so the class loader answers what the registry table did.
	 */
	function _registry_check_code($type, $name = null)
	{
		return match ($type) {
			'class' => class_exists((string) $name),
			'interface' => interface_exists((string) $name),
			'trait' => trait_exists((string) $name),
			default => false,
		};
	}
}

if (!function_exists('drupal_cache_system_paths')) {
	/**
	 * Writes the system paths of the page to the path cache, as Drupal 7's drupal_cache_system_paths() did.
	 */
	function drupal_cache_system_paths()
	{
		CompatibilityRecord::note(
			'drupal_cache_system_paths()',
			CompatibilityRecord::REFUSED,
			'Drupal 11 keeps no per-page system path cache; nothing was written',
		);
	}
}

if (!function_exists('module_implements_write_cache')) {
	/**
	 * Writes the hook implementations to the bootstrap cache, as Drupal 7's module_implements_write_cache() did.
	 */
	function module_implements_write_cache()
	{
		CompatibilityRecord::note(
			'module_implements_write_cache()',
			CompatibilityRecord::REFUSED,
			'Drupal 11 keeps hook implementations in its own container cache; nothing was written',
		);
	}
}

if (!function_exists('drupal_page_set_cache')) {
	/**
	 * Stores the rendered page in the page cache, as Drupal 7's drupal_page_set_cache() did.
	 */
	function drupal_page_set_cache()
	{
		CompatibilityRecord::note(
			'drupal_page_set_cache()',
			CompatibilityRecord::REFUSED,
			'the Drupal 7 output buffer is not captured; the page was not stored in the page cache',
		);
		return null;
	}
}

if (!function_exists('_system_theme_settings_validate_path')) {
	/**
	 * Returns a valid theme image path or false, as Drupal 7's _system_theme_settings_validate_path() did.
	 */
	function _system_theme_settings_validate_path($path)
	{
		if (drupal_realpath($path) == $path) {
			return false;
		}
		if (is_file($path)) {
			return $path;
		}
		if (file_uri_scheme($path) === false) {
			$path = 'public://' . $path;
		}
		if (is_file($path)) {
			return $path;
		}
		return false;
	}
}

if (!function_exists('_user_mail_text')) {
	/**
	 * Returns the text of an account mail, as Drupal 7's _user_mail_text() did.
	 *
	 * The default text comes from the user.mail config, which Drupal 11 ships with new wording.
	 * A user_mail_ variable still overrides it.
	 */
	function _user_mail_text($key, $language = null, $variables = [], $replace = true)
	{
		$langcode = $language->language ?? null;
		if ($admin_setting = variable_get('user_mail_' . $key, false)) {
			$text = $admin_setting;
		} elseif (preg_match('/^(.+)_(subject|body)$/', $key, $matches)) {
			$languages = $langcode === null ? null : \Drupal::languageManager();
			$mail =
				$languages instanceof ConfigurableLanguageManagerInterface
					? $languages->getLanguageConfigOverride($langcode, 'user.mail')
					: \Drupal::config('user.mail');
			$text = $mail->get($matches[1] . '.' . $matches[2]);
		} else {
			return null;
		}
		if (!$replace) {
			return $text;
		}
		return token_replace($text, $variables, [
			'langcode' => $langcode,
			'sanitize' => false,
			'clear' => true,
		]);
	}
}

if (!function_exists('comment_get_display_page')) {
	/**
	 * Returns the page of a comment in its node's list, as Drupal 7's comment_get_display_page() did.
	 */
	function comment_get_display_page($cid, $node_type)
	{
		$storage = \Drupal::entityTypeManager()->getStorage('comment');
		$comment = $storage->load($cid);
		$ordinal = 0;
		if ($comment !== null) {
			$query = $storage
				->getQuery()
				->accessCheck(false)
				->condition('entity_type', 'node')
				->condition('entity_id', $comment->getCommentedEntityId());
			if (!\Drupal::currentUser()->hasPermission('administer comments')) {
				$query->condition('status', COMMENT_PUBLISHED);
			}
			$flat =
				variable_get('comment_default_mode_' . $node_type, COMMENT_MODE_THREADED) ==
				COMMENT_MODE_FLAT;
			// compares threads in PHP; a count query would need the thread ordering in SQL
			foreach ($storage->loadMultiple($query->execute()) as $other) {
				if ($flat) {
					$before = $other->id() < $comment->id();
				} else {
					$before =
						strcmp(
							substr($other->get('thread')->value, 0, -1),
							substr($comment->get('thread')->value, 0, -1),
						) < 0;
				}
				$ordinal += $before ? 1 : 0;
			}
		}
		return floor($ordinal / variable_get('comment_default_per_page_' . $node_type, 50));
	}
}

if (!function_exists('translation_path_get_translations')) {
	/**
	 * Returns the translated paths of a node path, as Drupal 7's translation_path_get_translations() did.
	 */
	function translation_path_get_translations($path)
	{
		$paths = [];
		if (
			preg_match('!^node/(\d+)(/.+|)$!', $path, $matches) &&
			($node = node_load((int) $matches[1])) &&
			!empty($node->tnid)
		) {
			foreach (
				translation_node_get_translations($node->tnid)
				as $language => $translation_node
			) {
				$paths[$language] = 'node/' . $translation_node->nid . $matches[2];
			}
		}
		return $paths;
	}
}

if (!function_exists('drupal_strip_dangerous_protocols')) {
	/**
	 * Removes the disallowed protocols from a URI, as Drupal 7's drupal_strip_dangerous_protocols() did.
	 *
	 * The protocols come from the filter_allowed_protocols variable. Drupal 11's UrlHelper reads a static
	 * list instead, so its helper is not used here.
	 */
	function drupal_strip_dangerous_protocols($uri)
	{
		$allowed_protocols = array_flip(
			variable_get('filter_allowed_protocols', [
				'ftp',
				'http',
				'https',
				'irc',
				'mailto',
				'news',
				'nntp',
				'rtsp',
				'sftp',
				'ssh',
				'tel',
				'telnet',
				'webcal',
			]),
		);
		do {
			$before = $uri;
			$colonpos = strpos($uri, ':');
			if ($colonpos > 0) {
				$protocol = substr($uri, 0, $colonpos);
				if (preg_match('![/?#]!', $protocol)) {
					break;
				}
				if (!isset($allowed_protocols[strtolower($protocol)])) {
					$uri = substr($uri, $colonpos + 1);
				}
			}
		} while ($before != $uri);
		return $uri;
	}
}

if (!function_exists('element_validate_number')) {
	/**
	 * Sets an error on a form element whose value is not a number, as Drupal 7's element_validate_number() did.
	 */
	function element_validate_number($element, &$form_state)
	{
		$value = $element['#value'];
		if ($value != '' && !is_numeric($value)) {
			form_error($element, t('%name must be a number.', ['%name' => $element['#title']]));
		}
	}
}

if (!function_exists('form_get_error')) {
	/**
	 * Returns the error of a form element or of its nearest parent, as Drupal 7's form_get_error() did.
	 */
	function form_get_error($element)
	{
		return _anachron_d7_form_error($element);
	}
}

if (!function_exists('file_create_htaccess')) {
	/**
	 * Writes an .htaccess file into a directory, as Drupal 7's file_create_htaccess() did.
	 *
	 * The rules are Drupal 7's. Drupal 11's HtaccessWriter only writes its default protected directories,
	 * so it cannot write one for a directory given here.
	 */
	function file_create_htaccess($directory, $private = true, $force_overwrite = false)
	{
		if (file_uri_scheme($directory)) {
			$directory = file_stream_wrapper_uri_normalize($directory);
		} else {
			$directory = rtrim($directory, '/\\');
		}
		$htaccess_path = $directory . '/.htaccess';
		if (file_exists($htaccess_path) && !$force_overwrite) {
			return;
		}
		$common_lines = <<<EOF
		# Turn off all options we don't need.
		Options None
		Options +FollowSymLinks

		# Set the catch-all handler to prevent scripts from being executed.
		SetHandler Drupal_Security_Do_Not_Remove_See_SA_2006_006
		<Files *>
		  # Override the handler again if we're run later in the evaluation list.
		  SetHandler Drupal_Security_Do_Not_Remove_See_SA_2013_003
		</Files>

		# If we know how to do it safely, disable the PHP engine entirely.
		<IfModule mod_php5.c>
		  php_flag engine off
		</IfModule>
		<IfModule mod_php7.c>
		  php_flag engine off
		</IfModule>
		EOF;
		$deny_lines = <<<EOF
		# Deny all requests from Apache 2.4+.
		<IfModule mod_authz_core.c>
		  Require all denied
		</IfModule>

		# Deny all requests from Apache 2.0-2.2.
		<IfModule !mod_authz_core.c>
		  Deny from all
		</IfModule>
		EOF;
		$htaccess_lines = $private ? $deny_lines . "\n\n" . $common_lines : $common_lines;
		if (file_put_contents($htaccess_path, $htaccess_lines)) {
			drupal_chmod($htaccess_path, 0444);
		} else {
			\Drupal::logger('file')->error('Unable to write a .htaccess file in %directory.', [
				'%directory' => $directory,
			]);
		}
	}
}

if (!function_exists('file_validate_extensions')) {
	/**
	 * Checks the extension of a file name, as Drupal 7's file_validate_extensions() did.
	 */
	function file_validate_extensions(object $file, $extensions)
	{
		$errors = [];
		$regex = '/\.(' . preg_replace('/ +/', '|', preg_quote($extensions)) . ')$/i';
		if (!preg_match($regex, $file->filename)) {
			$errors[] = t('Only files with the following extensions are allowed: %files-allowed.', [
				'%files-allowed' => $extensions,
			]);
		}
		return $errors;
	}
}

if (!function_exists('drupal_move_uploaded_file')) {
	/**
	 * Moves an uploaded file, retrying with its real path, as Drupal 7's drupal_move_uploaded_file() did.
	 */
	function drupal_move_uploaded_file($filename, $uri)
	{
		$result = @move_uploaded_file($filename, $uri);
		if (!$result) {
			$realpath = drupal_realpath($uri);
			$result = move_uploaded_file($filename, $realpath ?: $uri);
		}
		return $result;
	}
}

if (!function_exists('file_field_widget_upload_validators')) {
	/**
	 * Returns the upload validators of a file field, as Drupal 7's file_field_widget_upload_validators() did.
	 *
	 * The file_validate() call skips a validator whose function does not exist, so
	 * file_validate_size must be defined before the size limit is enforced.
	 */
	function file_field_widget_upload_validators($field, $instance)
	{
		$max_filesize = parse_size(file_upload_max_size());
		$instance_max = parse_size($instance['settings']['max_filesize'] ?? '0');
		if ($instance_max > 0 && $instance_max < $max_filesize) {
			$max_filesize = $instance_max;
		}
		$validators = [];
		$validators['file_validate_size'] = [$max_filesize];
		if (!empty($instance['settings']['file_extensions'])) {
			$validators['file_validate_extensions'] = [$instance['settings']['file_extensions']];
		}
		return $validators;
	}
}

if (!function_exists('_file_field_get_description_from_element')) {
	/**
	 * Returns the description of a file element, or its file name.
	 *
	 * As Drupal 7's _file_field_get_description_from_element() did.
	 */
	function _file_field_get_description_from_element($element)
	{
		if (!empty($element['#default_value']['description'])) {
			return $element['#default_value']['description'];
		}
		if (!empty($element['#default_value']['filename'])) {
			return $element['#default_value']['filename'];
		}
		return false;
	}
}

if (!function_exists('file_managed_file_process')) {
	/**
	 * Processes a managed_file element, as Drupal 7's file_managed_file_process() did.
	 */
	function file_managed_file_process($element, &$form_state, $form)
	{
		CompatibilityRecord::note(
			'file_managed_file_process()',
			CompatibilityRecord::REFUSED,
			'the Drupal 11 managed_file element builds its own upload button and ajax; the Drupal 7 process was not run',
		);
		return $element;
	}
}

if (!function_exists('file_field_widget_process')) {
	/**
	 * Adds the display and description controls to a file field widget.
	 *
	 * As Drupal 7's file_field_widget_process() did.
	 */
	function file_field_widget_process($element, &$form_state, $form)
	{
		CompatibilityRecord::note(
			'file_field_widget_process()',
			CompatibilityRecord::REFUSED,
			'the Drupal 11 file widget builds its own display and description controls; the Drupal 7 process was not run',
		);
		return $element;
	}
}

if (!function_exists('file_field_widget_settings_form')) {
	/**
	 * Returns the settings form of a file field widget, as Drupal 7's file_field_widget_settings_form() did.
	 */
	function file_field_widget_settings_form($field, $instance)
	{
		CompatibilityRecord::note(
			'file_field_widget_settings_form()',
			CompatibilityRecord::REFUSED,
			'the Drupal 7 settings form is not built; Drupal 11 builds the widget settings itself',
		);
		return [];
	}
}

if (!function_exists('file_field_widget_submit')) {
	/**
	 * Submit handler for the upload and remove buttons of a file field widget.
	 *
	 * As Drupal 7's file_field_widget_submit() did.
	 */
	function file_field_widget_submit($form, &$form_state)
	{
		CompatibilityRecord::note(
			'file_field_widget_submit()',
			CompatibilityRecord::REFUSED,
			'the Drupal 11 file widget rebuilds its values on submit; the Drupal 7 handler was not run',
		);
	}
}

if (!function_exists('image_field_widget_process')) {
	/**
	 * Adds the preview and alt and title fields to an image field widget.
	 *
	 * As Drupal 7's image_field_widget_process() did.
	 */
	function image_field_widget_process($element, &$form_state, $form)
	{
		CompatibilityRecord::note(
			'image_field_widget_process()',
			CompatibilityRecord::REFUSED,
			'the Drupal 11 image widget builds its own preview and alt and title fields; the Drupal 7 process was not run',
		);
		return $element;
	}
}

if (!function_exists('image_effect_definition_load')) {
	/**
	 * Returns the definition of an image effect, as Drupal 7's image_effect_definition_load() did.
	 *
	 * Drupal 11 image effects are plugins with no Drupal 7 definition array, so an unknown
	 * definition is returned and no effect is found.
	 */
	function image_effect_definition_load($effect, $style_name = null)
	{
		CompatibilityRecord::note(
			'image_effect_definition_load()',
			CompatibilityRecord::REFUSED,
			'image effects are Drupal 11 plugins with no Drupal 7 definition array; no definition is returned',
		);
		return false;
	}
}

if (!function_exists('image_style_transform_dimensions')) {
	/**
	 * Applies the effects of an image style to a set of dimensions.
	 *
	 * As Drupal 7's image_style_transform_dimensions() did.
	 *
	 * Each Drupal 11 effect transforms the dimensions itself, so the Drupal 7 dimensions callbacks are not used.
	 */
	function image_style_transform_dimensions($style_name, array &$dimensions)
	{
		$style = ImageStyle::load($style_name);
		if ($style === null) {
			return;
		}
		// a Drupal 7 call has no source uri, and the core effects do not read it
		$style->transformDimensions($dimensions, '');
	}
}

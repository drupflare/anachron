<?php

/**
 * @file
 * Drupal 7 functions from modules/system.
 */

declare(strict_types=1);

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Datetime\Entity\DateFormat;
use Drupal\Core\Url;
use Drupal\system\Plugin\ImageToolkit\GDToolkit;

if (!function_exists('system_rebuild_theme_data')) {
	/**
	 * Rescans the themes and returns them, as Drupal 7's system_rebuild_theme_data() did.
	 *
	 * @return array
	 *   Theme objects keyed by machine name, with name, filename, info, type and status.
	 */
	function system_rebuild_theme_data()
	{
		$installed = Drupal::config('core.extension')->get('theme') ?? [];
		$themes = [];
		foreach (
			Drupal::service('extension.list.theme')->reset()->getList()
			as $name => $extension
		) {
			$themes[$name] = (object) [
				'name' => $name,
				'type' => 'theme',
				'filename' => $extension->getPathname(),
				'info' => $extension->info,
				'status' => array_key_exists($name, $installed) ? 1 : 0,
			];
		}
		ksort($themes);
		return $themes;
	}
}

if (!function_exists('system_get_date_types')) {
	/**
	 * Returns the date types, as Drupal 7's system_get_date_types() did.
	 *
	 * @param string|null $type
	 *   A type name, or null for all types.
	 *
	 * @return array|false
	 *   The type or types, or false for an unknown type.
	 */
	function system_get_date_types($type = null)
	{
		$types = [];
		$titles = ['long' => t('Long'), 'medium' => t('Medium'), 'short' => t('Short')];
		foreach ($titles as $id => $title) {
			$types[$id] = [
				'type' => $id,
				'title' => (string) $title,
				'locked' => 1,
				'module' => 'system',
				'is_new' => false,
			];
		}
		return $type ? $types[$type] ?? false : $types;
	}
}

if (!function_exists('system_get_date_formats')) {
	/**
	 * Returns the date formats by date type, as Drupal 7's system_get_date_formats() did.
	 *
	 * Each Drupal 11 date format entity gives one format for its type. Drupal 7 could hold several
	 * formats per type, and the dfid values here are numbered per request.
	 *
	 * @param string|null $type
	 *   A type name, or null for all types.
	 *
	 * @return array|false
	 *   The formats of the type, or all formats keyed by type, or false for an unknown type.
	 */
	function system_get_date_formats($type = null)
	{
		$formats = [];
		$dfid = 1;
		foreach (DateFormat::loadMultiple() as $id => $date_format) {
			if (!in_array($id, ['long', 'medium', 'short'], true)) {
				continue;
			}
			$pattern = $date_format->getPattern();
			$formats[$id][$pattern] = [
				'dfid' => $dfid++,
				'format' => $pattern,
				'type' => $id,
				'locales' => [],
				'locked' => (int) $date_format->isLocked(),
				'module' => 'system',
				'is_new' => false,
			];
		}
		return $type ? $formats[$type] ?? false : $formats;
	}
}

if (!function_exists('system_settings_form')) {
	/**
	 * Adds the save button and submit handler to a settings form, as Drupal 7's system_settings_form() did.
	 *
	 * @param array $form
	 *   The form.
	 *
	 * @return array
	 *   The form with the actions, submit handler and theme set.
	 */
	function system_settings_form($form)
	{
		$form['actions']['#type'] = 'actions';
		$form['actions']['submit'] = ['#type' => 'submit', '#value' => t('Save configuration')];

		if (
			!empty(Drupal::requestStack()->getCurrentRequest()?->request->all()) &&
			form_get_errors()
		) {
			drupal_set_message(
				t('The settings have not been saved because of the errors.'),
				'error',
			);
		}
		$form['#submit'][] = 'system_settings_form_submit';
		if (!isset($form['#theme'])) {
			$form['#theme'] = 'system_settings_form';
		}
		return $form;
	}
}

if (!function_exists('system_settings_form_submit')) {
	/**
	 * Saves the submitted settings, as Drupal 7's system_settings_form_submit() did.
	 *
	 * Each value is stored with variable_set(). Button and token keys are skipped.
	 *
	 * @param array $form
	 *   The form.
	 * @param \Drupflare\Anachron\Drupal\Form\ArrayAccessFormState $form_state
	 *   The form state.
	 */
	function system_settings_form_submit($form, &$form_state)
	{
		form_state_values_clean($form_state);
		foreach (['op', 'form_build_id', 'form_token', 'form_id'] as $key) {
			unset($form_state['values'][$key]);
		}
		foreach ($form_state['values'] as $key => $value) {
			if (is_array($value) && isset($form_state['values']['array_filter'])) {
				$value = array_keys(array_filter($value));
			}
			variable_set($key, $value);
		}
		drupal_set_message(t('The configuration options have been saved.'));
	}
}

if (!function_exists('confirm_form')) {
	/**
	 * Builds a confirmation form, as Drupal 7's confirm_form() did.
	 *
	 * The cancel link uses the Drupal 7 #href and #options keys. Drupal 11's link element reads #url,
	 * so the link may render without its target.
	 *
	 * @param array $form
	 *   The form to extend.
	 * @param string $question
	 *   The question, used as the page title.
	 * @param string|array $path
	 *   The cancel path, or a path array.
	 * @param string|null $description
	 *   The description.
	 * @param string|null $yes
	 *   The confirm button label.
	 * @param string|null $no
	 *   The cancel link label.
	 * @param string $name
	 *   The name of the hidden confirmation field.
	 *
	 * @return array
	 *   The form.
	 */
	function confirm_form(
		$form,
		$question,
		$path,
		$description = null,
		$yes = null,
		$no = null,
		$name = 'confirm',
	) {
		$description = $description ?? t('This action cannot be undone.');

		$destination = Drupal::requestStack()->getCurrentRequest()?->query->get('destination');
		if ($destination !== null) {
			$options = drupal_parse_url($destination);
		} elseif (is_array($path)) {
			$options = $path;
		} else {
			$options = ['path' => $path];
		}

		drupal_set_title($question, PASS_THROUGH);

		$form['#attributes']['class'][] = 'confirmation';
		$form['description'] = ['#markup' => $description];
		$form[$name] = ['#type' => 'hidden', '#value' => 1];

		$form['actions'] = ['#type' => 'actions'];
		$form['actions']['submit'] = ['#type' => 'submit', '#value' => $yes ? $yes : t('Confirm')];
		$form['actions']['cancel'] = [
			'#type' => 'link',
			'#title' => $no ? $no : t('Cancel'),
			'#href' => $options['path'],
			'#options' => $options,
			'#url' => _confirm_form_cancel_url($options),
		];
		if (!isset($form['#theme'])) {
			$form['#theme'] = 'confirm_form';
		}
		return $form;
	}
}

if (!function_exists('_confirm_form_cancel_url')) {
	/**
	 * Builds the Drupal 11 URL of a confirm form's cancel link from the Drupal 7 path options.
	 *
	 * @param array $options
	 *   The path array: `path` and, optionally, `query` and `fragment`.
	 */
	function _confirm_form_cancel_url(array $options): Url
	{
		$path = (string) $options['path'];
		if ($path === '<front>') {
			$url = Url::fromRoute('<front>');
		} elseif (UrlHelper::isExternal($path)) {
			$url = Url::fromUri($path);
		} else {
			$url = Url::fromUserInput('/' . ltrim($path, '/'));
		}
		return $url->setOptions(
			array_intersect_key($options, ['query' => 1, 'fragment' => 1, 'absolute' => 1]) +
				$url->getOptions(),
		);
	}
}

if (!function_exists('system_time_zones')) {
	/**
	 * Returns the time zones with their current time, as Drupal 7's system_time_zones() did.
	 *
	 * Only the regions Drupal 7 listed are returned; the legacy aliases PHP still ships are not.
	 *
	 * @param mixed $blank
	 *   When set, the list starts with an empty "none selected" entry.
	 *
	 * @return array<string, string>
	 *   Labels keyed by time zone identifier, sorted by label.
	 */
	function system_time_zones($blank = null)
	{
		$zones = $blank ? ['' => (string) t('- None selected -')] : [];
		$regions = 'Africa|America|Antarctica|Arctic|Asia|Atlantic|Australia|Europe|Indian|Pacific';
		$format = variable_get('date_format_long', 'l, F j, Y - H:i') . ' O';
		foreach (timezone_identifiers_list() as $zone) {
			if (!preg_match('!^((' . $regions . ')/|UTC$)!', $zone)) {
				continue;
			}
			$date = \Drupal::service('date.formatter')->format(
				\Drupal::time()->getRequestTime(),
				'custom',
				$format,
				$zone,
			);
			$zones[$zone] = (string) t('@zone: @date', [
				'@zone' => t(str_replace('_', ' ', $zone)), // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
				'@date' => $date,
			]);
		}
		asort($zones);
		return $zones;
	}
}

if (!function_exists('_system_rebuild_theme_data')) {
	/**
	 * Returns every installed theme keyed by name, as Drupal 7's _system_rebuild_theme_data() did.
	 *
	 * Reads the Drupal 11 theme extension list, which replaces the Drupal 7 file scan. Theme
	 * engines and the system_theme_info hook are not read. See the refusals table.
	 *
	 * @return object[]
	 *   Objects with 'name', 'filename', 'uri' and 'info' properties.
	 */
	function _system_rebuild_theme_data()
	{
		$list = \Drupal::service('extension.list.theme')->reset()->getList();
		$themes = [];
		foreach ($list as $name => $extension) {
			$themes[$name] = (object) [
				'name' => $name,
				'filename' => $extension->getPathname(),
				'uri' => $extension->getPathname(),
				// getExtensionInfo() answers for installed themes only, and the list holds every theme
				'info' => $extension->info,
			];
		}
		return $themes;
	}
}

if (!function_exists('system_date_format_locale')) {
	/**
	 * Returns the locale date formats of a language, as Drupal 7's system_date_format_locale() did.
	 *
	 * Reads the date_format_locale table when the site still has it. Drupal 11 keeps date formats
	 * as configuration and does not store them per language, so a site without the table
	 * returns false for every language.
	 *
	 * @param string|null $langcode
	 *   The language code.
	 * @param string|null $type
	 *   The date type, such as short, medium or long.
	 *
	 * @return string|array|false
	 *   The format for the type, the formats of the language, or false.
	 */
	function system_date_format_locale($langcode = null, $type = null)
	{
		$formats = &drupal_static(__FUNCTION__);

		if (empty($formats)) {
			$formats = [];
			$database = \Drupal::database();
			if ($database->schema()->tableExists('date_format_locale')) {
				$records = $database
					->select('date_format_locale', 'dfl')
					->fields('dfl', ['format', 'type', 'language'])
					->execute();
				foreach ($records as $record) {
					$formats[$record->language][$record->type] = $record->format;
				}
			}
		}

		if ($type && $langcode && !empty($formats[$langcode][$type])) {
			return $formats[$langcode][$type];
		}
		if ($langcode && !empty($formats[$langcode])) {
			return $formats[$langcode];
		}
		return false;
	}
}

if (!function_exists('system_retrieve_file')) {
	/**
	 * Downloads a remote file into the file system, as Drupal 7's system_retrieve_file() did.
	 *
	 * @param string $url
	 *   The remote URL.
	 * @param string|null $destination
	 *   A directory or a file path. Null saves into the default scheme.
	 * @param bool $managed
	 *   Whether to save the file as a managed file.
	 * @param int $replace
	 *   What to do when the destination exists, one of the FILE_EXISTS_ constants.
	 *
	 * @return string|false
	 *   The local path or URI, or false on failure.
	 */
	function system_retrieve_file(
		$url,
		$destination = null,
		$managed = false,
		$replace = FILE_EXISTS_RENAME,
	) {
		$parsedUrl = parse_url($url);
		if ($destination === null) {
			$path = file_build_uri(drupal_basename($parsedUrl['path']));
		} elseif (is_dir(drupal_realpath($destination))) {
			$path = str_replace('///', '//', "$destination/") . drupal_basename($parsedUrl['path']);
		} else {
			$path = $destination;
		}

		$result = drupal_http_request($url);
		if ($result->code != 200) {
			drupal_set_message(
				t('HTTP error @errorcode occurred when trying to fetch @remote.', [
					'@errorcode' => $result->code,
					'@remote' => $url,
				]),
				'error',
			);
			return false;
		}

		$local = $managed
			? file_save_data($result->data, $path, $replace)
			: file_unmanaged_save_data($result->data, $path, $replace);
		if (!$local) {
			drupal_set_message(
				t('@remote could not be saved to @path.', ['@remote' => $url, '@path' => $path]),
				'error',
			);
		}
		return $local;
	}
}

if (!function_exists('_system_update_bootstrap_status')) {
	/**
	 * Flags the modules that implement bootstrap hooks, as Drupal 7's _system_update_bootstrap_status() did.
	 *
	 * Drupal 11 has no bootstrap column and no bootstrap hooks to flag, so this does nothing.
	 */
	function _system_update_bootstrap_status() {}
}

if (!function_exists('system_admin_menu_block')) {
	/**
	 * Returns the child links of an admin menu item, as Drupal 7's system_admin_menu_block() did.
	 *
	 * Drupal 11 has no menu_links table that maps router paths to child links, so this returns an empty list.
	 *
	 * @param array $item
	 *   The router item. Ignored.
	 *
	 * @return array
	 *   An empty list.
	 */
	function system_admin_menu_block($item)
	{
		return [];
	}
}

if (!function_exists('system_admin_menu_block_page')) {
	/**
	 * The index page of an admin section, listing its child links, as Drupal 7 did.
	 *
	 * Core builds it from the menu link of the current route.
	 */
	function system_admin_menu_block_page()
	{
		return \Drupal::service('system.manager')->getBlockContents();
	}
}

if (!function_exists('system_sort_modules_by_info_name')) {
	/**
	 * Orders two module or theme objects by the name in their info, as Drupal 7 did.
	 *
	 * @param object $a
	 *   The first extension object, with an info array.
	 * @param object $b
	 *   The second extension object.
	 *
	 * @return int
	 *   Less than, equal to or greater than zero, case-insensitively.
	 */
	function system_sort_modules_by_info_name($a, $b)
	{
		return strcasecmp($a->info['name'], $b->info['name']);
	}
}

if (!function_exists('image_gd_check_settings')) {
	/**
	 * Reports whether the GD toolkit is available, as Drupal 7's image_gd_check_settings() did.
	 *
	 * @return bool
	 *   True when GD is available.
	 */
	function image_gd_check_settings()
	{
		return GDToolkit::isAvailable();
	}
}

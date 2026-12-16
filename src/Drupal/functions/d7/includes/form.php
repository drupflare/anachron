<?php

/**
 * @file
 * Drupal 7 functions from includes/form.
 */

declare(strict_types=1);

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupflare\Anachron\Drupal\Form\ArrayAccessFormState;
use Drupflare\Anachron\Drupal\Form\DrupalGetForm;

if (!function_exists('form_state_defaults')) {
	/**
	 * Returns the default form state, as Drupal 7's form_state_defaults() did.
	 *
	 * @return array
	 *   The default form state keys and values.
	 */
	function form_state_defaults()
	{
		return [
			'rebuild' => false,
			'rebuild_info' => [],
			'redirect' => null,
			'build_info' => [
				'args' => [],
				'files' => [],
			],
			'temporary' => [],
			'submitted' => false,
			'executed' => false,
			'programmed' => false,
			'programmed_bypass_access_check' => true,
			'cache' => false,
			'method' => 'post',
			'groups' => [],
			'buttons' => [],
		];
	}
}

if (!function_exists('form_builder')) {
	/**
	 * Builds a form from its form ID, as Drupal 7's form_builder() did.
	 *
	 * The form is built again from its form ID rather than processing an existing $form array.
	 *
	 * @param string $form_id
	 *   The form ID.
	 * @param array $form
	 *   Receives the built form.
	 * @param array $form_state
	 *   The form state. Drupal 11 may hand back a FormStateInterface object in its place.
	 *
	 * @param-out FormStateInterface|array $form_state
	 *
	 * @return array
	 *   The built form.
	 */
	function form_builder($form_id, &$form, &$form_state)
	{
		$form = drupal_build_form($form_id, $form_state);
		return $form;
	}
}

if (!function_exists('form_execute_handlers')) {
	/**
	 * Runs the validate or submit handlers of a form, as Drupal 7's form_execute_handlers() did.
	 *
	 * Handlers that the triggering button sets replace the form-level handlers, as they did in
	 * Drupal 7. Drupal 7 queued submit handlers into a pending batch; this port runs them in place
	 * because the batch API is not ported.
	 *
	 * @param string $type
	 *   The handler type, 'validate' or 'submit'.
	 * @param array $form
	 *   The form.
	 * @param array $form_state
	 *   The form state, passed by reference as in Drupal 7.
	 *
	 * @return bool
	 *   True when at least one handler ran.
	 */
	function form_execute_handlers($type, &$form, &$form_state)
	{
		$return = false;
		if (isset($form_state[$type . '_handlers'])) {
			$handlers = $form_state[$type . '_handlers'];
		} elseif (isset($form['#' . $type])) {
			$handlers = $form['#' . $type];
		} else {
			$handlers = [];
		}
		foreach ($handlers as $function) {
			$function($form, $form_state);
			$return = true;
		}
		return $return;
	}
}

if (!function_exists('form_clear_error')) {
	/**
	 * Clears every error that form_set_error() recorded, as Drupal 7's form_clear_error() did.
	 */
	function form_clear_error()
	{
		drupal_static_reset('form_set_error');
	}
}

if (!function_exists('form_get_cache')) {
	/**
	 * Fetches a cached form and its state, as Drupal 7's form_get_cache() did.
	 *
	 * The form and state are read from the expirable key value store that Drupal 11's form cache
	 * uses, and the token check matches Drupal 7. The cached state replaces the given state rather
	 * than merging into it, and the files the cached build info names are not loaded. Drupal 7
	 * gave an immutable cached form a new build ID; this does not.
	 *
	 * @param string $form_build_id
	 *   The form build ID.
	 * @param array $form_state
	 *   The form state. It is replaced by a form state object.
	 *
	 * @param-out FormStateInterface|array $form_state
	 *
	 * @return array|null
	 *   The cached form, or null when none is cached or its token does not validate.
	 */
	function form_get_cache($form_build_id, &$form_state)
	{
		$store = \Drupal::service('keyvalue.expirable');
		$form = $store->get('form')->get($form_build_id);
		if (!$form) {
			return null;
		}
		$valid = isset($form['#cache_token'])
			? drupal_valid_token($form['#cache_token'])
			: \Drupal::currentUser()->isAnonymous();
		if (!$valid) {
			return null;
		}
		$state =
			$form_state instanceof FormStateInterface ? $form_state : new ArrayAccessFormState();
		if (!($form_state instanceof FormStateInterface)) {
			foreach ((array) $form_state as $offset => $value) {
				$state[$offset] = $value;
			}
		}
		if ($stored = $store->get('form_state')->get($form_build_id)) {
			$state->setFormState($stored);
		}
		$form_state = $state;
		return $form;
	}
}

if (!function_exists('drupal_retrieve_form')) {
	/**
	 * Builds the unprocessed form array from its constructor, as Drupal 7's drupal_retrieve_form() did.
	 *
	 * @param string $form_id
	 *   The form ID.
	 * @param array $form_state
	 *   The form state, passed by reference as in Drupal 7.
	 *
	 * @return array
	 *   The form array returned by the constructor.
	 */
	function drupal_retrieve_form($form_id, &$form_state)
	{
		$form_state['build_info']['form_id'] = $form_id;

		if (!isset($form_state['build_info']['files']['menu']) && !defined('MAINTENANCE_MODE')) {
			$item = menu_get_item();
			if (!empty($item['include_file'])) {
				$form_state['build_info']['files']['menu'] = $item['include_file'];
			}
		}

		$args = $form_state['build_info']['args'];
		$callback = null;

		if (!function_exists($form_id)) {
			$forms = \Drupal::moduleHandler()->invokeAll('forms', [$form_id, $args]);
			$form_definition = $forms[$form_id] ?? [];
			if (isset($form_definition['callback arguments'])) {
				$args = array_merge($form_definition['callback arguments'], $args);
			}
			if (isset($form_definition['callback'])) {
				$callback = $form_definition['callback'];
				$form_state['build_info']['base_form_id'] =
					$form_definition['base_form_id'] ?? $callback;
			}
			if (
				!isset($form_state['wrapper_callback']) &&
				isset($form_definition['wrapper_callback'])
			) {
				$form_state['wrapper_callback'] = $form_definition['wrapper_callback'];
			}
		}

		$form = [];
		$args = array_merge([$form, &$form_state], $args);

		if (
			isset($form_state['wrapper_callback']) &&
			is_callable($form_state['wrapper_callback'])
		) {
			$form = call_user_func_array($form_state['wrapper_callback'], $args);
			$args[0] = $form;
		}

		return call_user_func_array($callback ?? $form_id, $args);
	}
}

if (!function_exists('drupal_process_form')) {
	/**
	 * Builds, validates, submits and redirects a form, as Drupal 7's drupal_process_form() did.
	 *
	 * The form is built on an ArrayAccessFormState by the Drupal 11 form builder, then validated
	 * and submitted by the form validator and submitter services. The state goes back to the
	 * caller as an array.
	 *
	 * @param string $form_id
	 *   The form ID.
	 * @param array $form
	 *   The form array, passed by reference.
	 * @param array $form_state
	 *   The form state, passed by reference.
	 */
	function drupal_process_form($form_id, &$form, &$form_state)
	{
		$state = _anachron_d7_form_state_object($form_state);
		$state->setValues([]);

		if ($form_state['method'] == 'get' && !empty($form_state['always_process'])) {
			$input = $state->getUserInput();
			if (!isset($input['form_build_id'])) {
				$input['form_build_id'] = $form['#build_id'];
			}
			if (!isset($input['form_id'])) {
				$input['form_id'] = $form_id;
			}
			if (!isset($input['form_token']) && isset($form['#token'])) {
				$input['form_token'] = drupal_get_token($form['#token']);
			}
			$state->setUserInput($input);
		}

		$form_object = \Drupal::classResolver(DrupalGetForm::class);
		$form_object->setFormId($form_id);
		$form = \Drupal::formBuilder()->buildForm($form_object, $state);

		if ($state->isProcessingInput()) {
			\Drupal::service('form_validator')->validateForm($form_id, $form, $state);

			if (!FormState::hasAnyErrors()) {
				Html::resetSeenIds();
			}

			if ($state->isSubmitted() && !FormState::hasAnyErrors() && !$state->isRebuilding()) {
				\Drupal::service('form_submitter')->doSubmitForm($form, $state);
				if ($state->isCached()) {
					\Drupal::service('form_cache')->deleteCache($form['#build_id']);
				}
				$state->setExecuted();
				$form_state = _anachron_d7_form_state_array($state, $form_state);
				drupal_redirect_form($form_state);
			}

			if (
				!$state->isProgrammed() &&
				($state->isRebuilding() || !$state->isExecuted()) &&
				!FormState::hasAnyErrors()
			) {
				$state->setRebuild();
				$form = \Drupal::formBuilder()->rebuildForm($form_id, $state, $form);
			}
		}

		$form_state = _anachron_d7_form_state_array($state, $form_state);
	}
}

if (!function_exists('form_options_flatten')) {
	/**
	 * Returns the option values of a form options array, as Drupal 7's form_options_flatten() did.
	 *
	 * @param array $array
	 *   The options, possibly nested or containing option groups.
	 *
	 * @return array
	 *   The option keys, each set to 1.
	 */
	function form_options_flatten($array)
	{
		$return = [];
		_anachron_d7_form_options_flatten($array, $return);
		return $return;
	}
}

if (!function_exists('drupal_redirect_form')) {
	/**
	 * Redirects after a form submission, as Drupal 7's drupal_redirect_form() did.
	 *
	 * @param array $form_state
	 *   The form state after submission.
	 */
	function drupal_redirect_form($form_state)
	{
		if (!empty($form_state['programmed'])) {
			return;
		}
		if (!empty($form_state['rebuild'])) {
			return;
		}
		if (!empty($form_state['no_redirect'])) {
			return;
		}
		if (!isset($form_state['redirect']) || $form_state['redirect'] !== false) {
			if (isset($form_state['redirect'])) {
				if (is_array($form_state['redirect'])) {
					call_user_func_array('drupal_goto', $form_state['redirect']);
				} else {
					$function = drupal_installation_attempted() ? 'install_goto' : 'drupal_goto';
					$function($form_state['redirect']);
				}
			}
			drupal_goto(current_path(), ['query' => drupal_get_query_parameters()]);
		}
	}
}

if (!function_exists('_form_set_class')) {
	/**
	 * Adds classes to a form element, as Drupal 7's _form_set_class() did.
	 *
	 * Adds required when the element is required, and error when it has a validation error.
	 *
	 * @param array $element
	 *   The form element, changed in place.
	 * @param array $class
	 *   Classes to add.
	 */
	function _form_set_class(&$element, $class = [])
	{
		if (!empty($class)) {
			if (!isset($element['#attributes']['class'])) {
				$element['#attributes']['class'] = [];
			}
			$element['#attributes']['class'] = array_merge(
				$element['#attributes']['class'],
				$class,
			);
		}
		if (!empty($element['#required'])) {
			$element['#attributes']['class'][] = 'required';
		}
		if (
			isset($element['#parents']) &&
			_anachron_d7_form_error($element) !== null &&
			!empty($element['#validated'])
		) {
			$element['#attributes']['class'][] = 'error';
		}
	}
}

if (!function_exists('form_process_radios')) {
	/**
	 * Expands a radios element into one radio element per option, as Drupal 7's form_process_radios() did.
	 *
	 * @param array $element
	 *   The radios element with #options.
	 *
	 * @return array
	 *   The element with a child radio for each option.
	 */
	function form_process_radios($element)
	{
		if (count($element['#options']) > 0) {
			$weight = 0;
			foreach ($element['#options'] as $key => $choice) {
				$weight += 0.001;
				$element += [$key => []];
				$parentsForId = array_merge($element['#parents'], [$key]);
				$element[$key] += [
					'#type' => 'radio',
					'#title' => $choice,
					'#return_value' => $key,
					'#default_value' => $element['#default_value'] ?? false,
					'#attributes' => $element['#attributes'],
					'#parents' => $element['#parents'],
					'#id' => drupal_html_id('edit-' . implode('-', $parentsForId)),
					'#ajax' => $element['#ajax'] ?? null,
					'#weight' => $weight,
				];
			}
		}
		return $element;
	}
}

if (!function_exists('form_process_checkboxes')) {
	/**
	 * Expands a checkboxes element into one checkbox per option, as Drupal 7's form_process_checkboxes() did.
	 *
	 * @param array $element
	 *   The checkboxes element with #options and #value.
	 *
	 * @return array
	 *   The element with a child checkbox for each option.
	 */
	function form_process_checkboxes($element)
	{
		$value = is_array($element['#value'] ?? null) ? $element['#value'] : [];
		$element['#tree'] = true;
		if (count($element['#options']) > 0) {
			if (!isset($element['#default_value']) || $element['#default_value'] == 0) {
				$element['#default_value'] = [];
			}
			$weight = 0;
			foreach ($element['#options'] as $key => $choice) {
				if ($key === 0) {
					$key = '0';
				}
				$weight += 0.001;
				$element += [$key => []];
				$element[$key] += [
					'#type' => 'checkbox',
					'#title' => $choice,
					'#return_value' => $key,
					'#default_value' => isset($value[$key]) ? $key : null,
					'#attributes' => $element['#attributes'],
					'#ajax' => $element['#ajax'] ?? null,
					'#weight' => $weight,
				];
			}
		}
		return $element;
	}
}

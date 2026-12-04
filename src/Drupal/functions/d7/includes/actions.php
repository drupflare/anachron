<?php

/**
 * @file
 * Drupal 7 functions from includes/actions.
 */

declare(strict_types=1);

use Drupal\Component\Plugin\ConfigurableInterface;

if (!function_exists('actions_list')) {
	/**
	 * Returns the action definitions, as Drupal 7's actions_list() did.
	 *
	 * Each entry has type, label and configurable. The callback is the plugin id, because Drupal 11
	 * actions are plugins and have no callback function.
	 *
	 * @param bool $reset
	 *   Whether to rebuild the list.
	 *
	 * @return array
	 *   The actions keyed by plugin id.
	 */
	function actions_list($reset = false)
	{
		static $actions = null;
		if ($actions === null || $reset) {
			$actions = [];
			foreach (
				Drupal::service('plugin.manager.action')->getDefinitions()
				as $id => $definition
			) {
				$actions[$id] = [
					'callback' => $id,
					'type' => $definition['type'] ?? '',
					'label' => (string) ($definition['label'] ?? $id),
					'configurable' => is_a(
						$definition['class'] ?? '',
						ConfigurableInterface::class,
						true,
					),
				];
			}
		}
		return $actions;
	}
}

if (!function_exists('actions_function_lookup')) {
	/**
	 * Finds an action ID from its hash, as Drupal 7's actions_function_lookup() did.
	 *
	 * Configurable actions are the Drupal 11 action entities that have a configuration.
	 *
	 * @param string $hash
	 *   The base64 hash of the action ID.
	 *
	 * @return string|false
	 *   The action ID, or false when none matches.
	 */
	function actions_function_lookup($hash)
	{
		foreach (actions_list() as $function => $array) {
			if (drupal_hash_base64($function) == $hash) {
				return $function;
			}
		}

		$aid = false;
		foreach (\Drupal::entityTypeManager()->getStorage('action')->loadMultiple() as $action) {
			$plugin = $action->getPlugin();
			if (
				$plugin instanceof ConfigurableInterface &&
				$plugin->getConfiguration() &&
				drupal_hash_base64($action->id()) == $hash
			) {
				$aid = $action->id();
				break;
			}
		}
		return $aid;
	}
}

if (!function_exists('actions_synchronize')) {
	/**
	 * Stores an action id for every action the modules provide, as Drupal 7's actions_synchronize() did.
	 *
	 * Drupal 11 discovers action plugins at run time and keeps no action id table, so there is nothing to store.
	 *
	 * @param bool $delete_orphans
	 *   Ignored.
	 */
	function actions_synchronize($delete_orphans = false) {}
}

if (!function_exists('actions_do')) {
	/**
	 * Runs one or more actions on an object, as Drupal 7's actions_do() did.
	 *
	 * Drupal 11 action plugins take only the object, so the context and the two extra arguments
	 * are not passed on. Configured action ids (numeric) are not stored in Drupal 11 and return false.
	 *
	 * @param string|int|array $actionIds
	 *   A plugin id, a list of plugin ids, or stored action ids.
	 * @param mixed $object
	 *   The object the actions act on.
	 * @param array|null $context
	 *   Ignored.
	 * @param mixed $a1
	 *   Ignored.
	 * @param mixed $a2
	 *   Ignored.
	 *
	 * @return array
	 *   The result of each action keyed by its id.
	 */
	function actions_do($actionIds, $object = null, $context = null, $a1 = null, $a2 = null)
	{
		static $stack;
		$stack++;
		if ($stack > variable_get('actions_max_stack', 35)) {
			watchdog(
				'actions',
				'Stack overflow: too many calls to actions_do(). Aborting to prevent infinite recursion.',
				[],
				WATCHDOG_ERROR,
			);
			return [];
		}

		$available = actions_list();
		$results = [];
		foreach (is_array($actionIds) ? $actionIds : [$actionIds] as $actionId) {
			if (is_numeric($actionId)) {
				$results[$actionId] = false;
			} elseif (isset($available[$actionId])) {
				$results[$actionId] = \Drupal::service('plugin.manager.action')
					->createInstance($actionId)
					->execute($object);
			}
		}

		$stack--;
		return $results;
	}
}

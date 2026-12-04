<?php

/**
 * @file
 * Drupal 7 functions from modules/update.
 */

declare(strict_types=1);

use Drupal\Component\Utility\Html;
use Drupal\update\Controller\UpdateController;

if (!function_exists('theme_update_report')) {
	/**
	 * Renders the update status report, as Drupal 7's theme_update_report() did.
	 *
	 * The table has the project name, installed version, latest version and status. Drupal 7's
	 * status icons and grouping are not reproduced.
	 *
	 * @param array $variables
	 *   The key data, either a list of projects or a message.
	 *
	 * @return string
	 *   The markup.
	 */
	function theme_update_report($variables)
	{
		$data = $variables['data'];
		$last = Drupal::state()->get('update_last_check', 0);
		$output =
			'<div class="update-last-check">' .
			t('Last checked: @date', [
				'@date' => Drupal::service('date.formatter')->format((int) $last, 'medium'),
			]) .
			'</div>';
		if (!is_array($data)) {
			return $output . '<p>' . Html::escape((string) $data) . '</p>';
		}
		$output .=
			'<table><thead><tr><th>' .
			t('Name') .
			'</th><th>' .
			t('Installed version') .
			'</th><th>' .
			t('Latest version') .
			'</th><th>' .
			t('Status') .
			'</th></tr></thead><tbody>';
		foreach ($data as $project) {
			$output .=
				'<tr><td>' .
				Html::escape((string) ($project['title'] ?? '')) .
				'</td><td>' .
				Html::escape((string) ($project['existing_version'] ?? '')) .
				'</td><td>' .
				Html::escape((string) ($project['latest_version'] ?? '')) .
				'</td><td>' .
				Html::escape((string) ($project['status'] ?? '')) .
				'</td></tr>';
		}
		return $output . '</tbody></table>';
	}
}

if (!function_exists('update_status')) {
	/**
	 * Returns the project status report, as Drupal 7's page callback did.
	 *
	 * @return array<string, mixed>
	 *   The render array from the Drupal 11 update module's report controller.
	 */
	function update_status()
	{
		return \Drupal::classResolver()
			->getInstanceFromDefinition(UpdateController::class)
			->updateStatus();
	}
}

if (!function_exists('update_manager_download_batch_finished')) {
	/**
	 * Reports the result of the update download batch, as Drupal 7's batch callback did.
	 *
	 * @param bool $success
	 *   True when the batch finished without a fatal error.
	 * @param array<string, mixed> $results
	 *   The batch results, with errors and projects.
	 */
	function update_manager_download_batch_finished($success, $results)
	{
		if (!empty($results['errors'])) {
			$error_list = [
				'title' => t('Downloading updates failed:'),
				'items' => $results['errors'],
			];
			drupal_set_message(theme('item_list', $error_list), 'error');
		} elseif ($success) {
			drupal_set_message(t('Updates downloaded successfully.'));
			\Drupal::request()
				->getSession()
				->set('update_manager_update_projects', $results['projects']);
			drupal_goto('admin/update/ready');
		} else {
			drupal_set_message(t('Fatal error trying to download.'), 'error');
		}
	}
}

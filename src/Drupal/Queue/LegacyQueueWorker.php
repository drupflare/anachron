<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Queue;

use Drupal\Core\Queue\QueueWorkerBase;
use Drupflare\Anachron\Php\CompatibilityRecord;
use function call_user_func;

/**
 * The Drupal 11 worker for a queue that a Drupal 7 `hook_cron_queue_info()` declared.
 *
 * Drupal 7 calls the worker callback with the item data alone, which is what processItem() does.
 */
final class LegacyQueueWorker extends QueueWorkerBase
{
	/**
	 * Calls the Drupal 7 worker callback with the item data.
	 *
	 * @param mixed $data
	 *   The queued item.
	 */
	public function processItem($data): void
	{
		call_user_func($this->getPluginDefinition()['worker callback'], $data);
	}

	/**
	 * Adds a worker definition for each Drupal 7 queue, keeping any Drupal 11 queue of that name.
	 *
	 * @param array<string, mixed> $definitions
	 *   The Drupal 11 queue worker definitions, changed in place.
	 * @param array<mixed> $queues
	 *   The Drupal 7 queues, keyed by queue name.
	 * @param array<string, string> $owners
	 *   The module that declared each queue.
	 */
	public static function addDefinitions(array &$definitions, array $queues, array $owners): void
	{
		foreach ($queues as $name => $queue) {
			if (!is_string($name) || !is_array($queue) || !isset($queue['worker callback'])) {
				CompatibilityRecord::note(
					'hook_cron_queue_info',
					CompatibilityRecord::REFUSED,
					'a queue without a worker callback is skipped',
				);
				continue;
			}
			if (isset($definitions[$name])) {
				CompatibilityRecord::note(
					'hook_cron_queue_info',
					CompatibilityRecord::REFUSED,
					"$name is skipped: a Drupal 11 queue worker has that name",
				);
				continue;
			}
			$definitions[$name] = [
				'id' => $name,
				'title' => $name,
				'class' => self::class,
				'cron' => ['time' => $queue['time'] ?? 15],
				'worker callback' => $queue['worker callback'],
			];
			if (isset($owners[$name])) {
				$definitions[$name]['provider'] = $owners[$name];
			}
		}
	}
}

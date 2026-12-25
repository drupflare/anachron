<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Update\UpdateHookRegistry;
use Drupflare\Anachron\Drupal\Switches;

/**
 * Drops equivalent-update records that a newer core minor wrote into the database.
 *
 * A newer minor marks an update this code does not define as equivalent to one it ran. Core's
 * update requirements refuse the update for that record, because neither function exists here.
 * With the switch on, a record whose ran update is above the newest update this code defines is
 * left out of that check. Nothing else reads the record, so the host's own updates still run.
 */
class LegacyUpdateHookRegistry extends UpdateHookRegistry
{
	public function getAllEquivalentUpdates(): array
	{
		$records = parent::getAllEquivalentUpdates();
		if (!Switches::on(Switches::IGNORE_NEWER_EQUIVALENT_UPDATES)) {
			return $records;
		}
		foreach ($records as $module => $equivalents) {
			// only enabled modules have their update functions scanned
			if (!in_array($module, $this->enabledModules, true)) {
				continue;
			}
			$newest = max($this->getAvailableUpdates($module) ?: [0]);
			$kept = array_filter(
				$equivalents,
				static fn(array $record): bool => $record['ran_update'] <= $newest,
			);
			if ($kept === []) {
				unset($records[$module]);
			} else {
				$records[$module] = $kept;
			}
		}
		return $records;
	}
}

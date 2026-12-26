<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Entity;

use Drupal\Core\Installer\InstallerKernel;
use Drupal\user\Entity\Role as CoreRole;

class Role extends CoreRole
{
	/**
	 * Keeps a grant made during install before its module defined it, as Drupal 7 stored it.
	 */
	public function calculateDependencies()
	{
		$granted = $this->permissions;
		parent::calculateDependencies();
		if (InstallerKernel::installationAttempted()) {
			$this->permissions = array_values(array_unique([...$this->permissions, ...$granted]));
		}
		return $this;
	}

	public function __toString()
	{
		return $this->label;
	}

	public function __set($name, $value): void
	{
		match ($name) {
			'rid' => ($this->id = $value),
			'name' => ($this->label = $value),
			default => parent::__set($name, $value),
		};
	}

	public function __get($name): mixed
	{
		return match ($name) {
			'rid' => $this->id,
			'name' => $this->label,
			default => parent::__get($name),
		};
	}

	public function __isset($name): bool
	{
		return match ($name) {
			'rid', 'name' => true,
			default => (bool) parent::__isset($name),
		};
	}
}

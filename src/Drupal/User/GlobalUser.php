<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\User;

use Drupal\Core\Session\AccountInterface;
use Drupal\user\UserInterface;
use Drupflare\Anachron\Drupal\Entity\Role;

final class GlobalUser implements AccountInterface
{
	/** @var array<string, mixed> */
	private array $overlay = [];

	private ?UserInterface $loaded = null;

	public function __construct(private readonly AccountInterface $inner) {}

	public function id()
	{
		return $this->inner->id();
	}

	public function getRoles($exclude_locked_roles = false)
	{
		return $this->inner->getRoles($exclude_locked_roles);
	}

	public function hasPermission($permission)
	{
		return $this->inner->hasPermission($permission);
	}

	public function hasRole(string $rid): bool
	{
		return $this->inner->hasRole($rid);
	}

	public function isAuthenticated()
	{
		return $this->inner->isAuthenticated();
	}

	public function isAnonymous()
	{
		return $this->inner->isAnonymous();
	}

	public function getPreferredLangcode($fallback_to_default = true)
	{
		return $this->inner->getPreferredLangcode($fallback_to_default);
	}

	public function getPreferredAdminLangcode($fallback_to_default = true)
	{
		return $this->inner->getPreferredAdminLangcode($fallback_to_default);
	}

	public function getAccountName()
	{
		return $this->inner->getAccountName();
	}

	public function getDisplayName()
	{
		return $this->inner->getDisplayName();
	}

	public function getEmail()
	{
		return $this->inner->getEmail();
	}

	public function getTimeZone()
	{
		return $this->inner->getTimeZone();
	}

	public function getLastAccessedTime()
	{
		return $this->inner->getLastAccessedTime();
	}

	public function __get(string $name): mixed
	{
		if (array_key_exists($name, $this->overlay)) {
			return $this->overlay[$name];
		}
		return match ($name) {
			'roles' => array_map(
				fn($role) => match ($role->id()) {
					'anonymous', 'authenticated' => strtolower((string) $role->label()),
					default => (string) $role->label(),
				},
				array_filter(
					array_map(
						[Role::class, 'load'],
						array_combine($this->getRoles(), $this->getRoles()),
					),
				),
			),
			'name' => $this->getAccountName(),
			'uid' => (int) $this->inner->id(),
			'mail' => $this->inner->isAnonymous() ? null : $this->inner->getEmail(),
			'timezone' => $this->inner->isAnonymous() ? null : $this->inner->getTimeZone(),
			'language' => $this->entity()?->get('preferred_langcode')->value,
			'access' => $this->inner->isAnonymous() ? null : $this->inner->getLastAccessedTime(),
			'status' => $this->inner->isAnonymous() ? 0 : (int) $this->entity()?->isActive(),
			'created' => self::int($this->entity()?->getCreatedTime()),
			'login' => self::int($this->entity()?->getLastLoginTime()),
			'init' => $this->entity()?->getInitialEmail(),
			'data' => $this->inner->isAnonymous() ? null : [],
			default => null,
		};
	}

	public function __set(string $name, $value): void
	{
		$this->overlay[$name] = $value;
	}

	public function __isset(string $name): bool
	{
		return $this->__get($name) !== null;
	}

	public function __unset(string $name): void
	{
		unset($this->overlay[$name]);
	}

	private static function int(mixed $value): ?int
	{
		return $value === null ? null : (int) $value;
	}

	private function entity(): ?UserInterface
	{
		if ($this->inner->isAnonymous() || !\Drupal::hasContainer()) {
			return null;
		}
		return $this->loaded ??= \Drupal::entityTypeManager()
			->getStorage('user')
			->load($this->inner->id());
	}
}

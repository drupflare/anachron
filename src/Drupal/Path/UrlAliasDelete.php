<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Path;

use Drupal\Core\Database\Connection;

/**
 * The delete builder db_delete('url_alias') returns.
 */
final class UrlAliasDelete
{
	/**
	 * @var array<int, array{0: string, 1: mixed, 2: string|null}>
	 */
	private array $conditions = [];

	public function __construct(private readonly Connection $connection) {}

	public function condition(string $field, mixed $value = null, ?string $operator = null): self
	{
		$this->conditions[] = [$field, $value, $operator];
		return $this;
	}

	public function execute(): int
	{
		return UrlAlias::delete($this->connection, $this->conditions);
	}
}

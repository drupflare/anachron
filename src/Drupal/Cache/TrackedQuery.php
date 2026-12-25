<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Cache;

use Drupal\Core\Database\Query\SelectInterface;
use Drupflare\Anachron\Drupal\Database\CountedStatement;
use Drupflare\Anachron\Drupal\Database\LegacyEntityTables;
use Drupflare\Anachron\Drupal\Database\Mirrors;
use Drupflare\Anachron\Drupal\Path\UrlAlias;

/**
 * A query builder that tags what it reads when it runs, or invalidates what it writes.
 */
final class TrackedQuery
{
	/**
	 * Wraps a builder.
	 *
	 * @param object $inner
	 *   The builder the connection returned.
	 * @param string $table
	 *   The table the builder was made for.
	 * @param bool $write
	 *   True for an insert, update, delete, merge or truncate.
	 */
	public function __construct(
		private readonly object $inner,
		private readonly string $table,
		private readonly bool $write,
	) {}

	/**
	 * Gives the SQL of the wrapped builder. Drupal 7 views prints it, so it must be a string.
	 */
	public function __toString(): string
	{
		return (string) $this->inner;
	}

	/**
	 * Forwards a call to the builder and tags or invalidates when it executes.
	 *
	 * @param string $method
	 *   The builder method called.
	 * @param array<int, mixed> $arguments
	 *   Its arguments.
	 *
	 * @return mixed
	 *   The builder's answer, or this wrapper when the builder answered itself.
	 */
	public function __call(string $method, array $arguments): mixed
	{
		// Drupal 7 passed the whole key array to key(); Drupal 11 takes a field and a value
		if ($method === 'key' && is_array($arguments[0] ?? null)) {
			$method = 'keys';
		}
		if (in_array($method, ['join', 'innerJoin', 'leftJoin', 'rightJoin', 'addJoin'], true)) {
			$at = $method === 'addJoin' ? 1 : 0;
			if (($arguments[$at] ?? null) === UrlAlias::TABLE) {
				$arguments[$at] = UrlAlias::select(\Drupal::database());
			}
			if (is_string($arguments[$at] ?? null)) {
				Mirrors::table(\Drupal::database(), $arguments[$at]);
				if (LegacyEntityTables::handles($arguments[$at])) {
					$arguments[$at] = LegacyEntityTables::select(
						\Drupal::database(),
						$arguments[$at],
					);
				}
			}
		}
		if ($method === 'condition' && is_array($arguments[1] ?? null)) {
			$arguments[2] = LegacyCondition::operator($arguments[1], $arguments[2] ?? null);
		}
		if (in_array($method, ['orConditionGroup', 'andConditionGroup'], true)) {
			return new LegacyCondition($method === 'orConditionGroup' ? 'OR' : 'AND');
		}
		if ($method === 'conditionGroupFactory') {
			return new LegacyCondition($arguments[0] ?? 'AND');
		}
		if ($method === 'execute') {
			try {
				if ($this->write) {
					$result = $this->inner->execute(...$arguments);
					LegacyTables::write([$this->table]);
					Mirrors::written(\Drupal::database(), $this->table);
					return $result;
				}
				$this->tagReads($this->inner);
				$statement = $this->inner->execute(...$arguments);
				return $statement !== null && $this->inner instanceof SelectInterface
					? new CountedStatement($statement, $this->inner)
					: $statement;
			} catch (\Throwable $e) {
				// views catches a failed query and shows nothing; the database channel keeps it
				\Drupal::logger('database')->error($e->getMessage());
				throw $e;
			}
		}
		// a builder handed to another builder, such as insert()->from(), must be the real one
		$arguments = array_map(
			static fn(mixed $argument): mixed => $argument instanceof self
				? $argument->inner
				: $argument,
			$arguments,
		);
		$result = $this->inner->$method(...$arguments);
		if ($result === $this->inner) {
			return $this;
		}
		return $result instanceof SelectInterface && !$this->write
			? new self($result, $this->table, false)
			: $result;
	}

	/**
	 * Tags the tables a select reads, subqueries included.
	 *
	 * @param object $select
	 *   The select builder.
	 */
	private function tagReads(object $select): void
	{
		try {
			$tables = [];
			foreach ($select->getTables() as $entry) {
				$table = $entry['table'] ?? null;
				if ($table instanceof SelectInterface) {
					$this->tagReads($table);
				} elseif (is_string($table)) {
					$tables[] = $table;
				} else {
					throw new \UnexpectedValueException('unreadable table entry');
				}
			}
			LegacyTables::read($tables);
		} catch (\Throwable) {
			LegacyCacheCollector::current()?->broad('a select whose tables could not be listed');
		}
	}
}

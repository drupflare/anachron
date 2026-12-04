<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Cache;

use Drupal\Core\Database\Query\Condition;

/**
 * A condition group that reads an array value with no operator as `IN`, as Drupal 7 did.
 */
final class LegacyCondition extends Condition
{
	/**
	 * {@inheritdoc}
	 */
	public function condition($field, $value = null, $operator = '=')
	{
		return parent::condition($field, $value, self::operator($value, $operator));
	}

	/**
	 * Gives `IN` to an array that had no operator, which Drupal 11 would read as `=` and refuse.
	 */
	public static function operator(mixed $value, mixed $operator): mixed
	{
		return is_array($value) && $value !== [] && ($operator === null || $operator === '=')
			? 'IN'
			: $operator;
	}
}

<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Entity;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Query\QueryFactoryInterface;

/**
 * Gives an entity query the access check Drupal 8 alpha set when it made one.
 *
 * Drupal 8 alpha code never called `accessCheck()` because the query checked access by default.
 * Drupal 11 throws unless the caller states it. The default here is the safe one, to check, and
 * a caller that states its own choice overrides it.
 */
final class LegacyQueryFactory implements QueryFactoryInterface
{
	public function __construct(private readonly QueryFactoryInterface $inner) {}

	/**
	 * {@inheritdoc}
	 */
	public function get(EntityTypeInterface $entity_type, $conjunction)
	{
		return $this->inner->get($entity_type, $conjunction)->accessCheck(true);
	}

	/**
	 * {@inheritdoc}
	 */
	public function getAggregate(EntityTypeInterface $entity_type, $conjunction)
	{
		return $this->inner->getAggregate($entity_type, $conjunction)->accessCheck(true);
	}
}

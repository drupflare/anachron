<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Entity;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Creates the field tables of a declared entity type and leaves its base table to `hook_schema()`.
 */
final class DeclaredStorageSchema extends SqlContentEntityStorageSchema
{
	protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = false)
	{
		return [];
	}

	// uninstalling the module drops its own tables, and the field module drops the field tables
	public function onEntityTypeDelete(EntityTypeInterface $entity_type) {}
}

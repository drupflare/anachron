<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Extension;

use Drupal\Core\Block\BlockPluginInterface;

/**
 * Builds the block object a Drupal 7 `hook_block_view_alter()` received.
 */
final class LegacyBlockObject
{
	/**
	 * Describes a block plugin as a Drupal 7 block object.
	 *
	 * @param \Drupal\Core\Block\BlockPluginInterface $plugin
	 *   The block plugin Drupal 11 passes to the alter.
	 */
	public static function fromPlugin(BlockPluginInterface $plugin): \stdClass
	{
		$definition = $plugin->getPluginDefinition();
		$delta = $plugin->getDerivativeId();
		$block = new \stdClass();
		$block->module = is_array($definition) ? (string) ($definition['provider'] ?? '') : '';
		$block->delta = (string) ($delta ?? $plugin->getPluginId());
		$block->title = (string) $plugin->label();
		$block->status = 1;
		$block->weight = 0;
		$block->region = '';
		return $block;
	}
}

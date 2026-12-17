<?php

declare(strict_types=1);

namespace Drupflare\Anachron\Drupal\Form;

use Drupal;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;

/**
 * Accepts the Drupal 8 constructor, which took only the config factory.
 */
abstract class LegacyConfigFormBase extends ConfigFormBase
{
	public function __construct(
		ConfigFactoryInterface $config_factory,
		?TypedConfigManagerInterface $typedConfigManager = null,
	) {
		parent::__construct(
			$config_factory,
			$typedConfigManager ?? Drupal::service('config.typed'),
		);
	}
}

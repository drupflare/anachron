<?php

namespace Drupal\uc_country\Entity;

/**
 * @ConfigEntityType(
 *   id = "uc_country",
 *   config_export = {"id", "name", "status"}, config_prefix = "country",
 * )
 */
#[\AllowDynamicProperties] class Country {}
